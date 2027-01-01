<?php
/**
 * Cache-independent rolling abuse-control state.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Persist rolling reservations without trusting request-local option caches. */
final class Abuse_Control_Store {
	private const VERSION            = 1;
	private const OPTION_PREFIX      = 'clm_overseer_abuse_';
	private const PURGE_BARRIER      = 'clm_overseer_uninstall_barrier';
	private const STATE_PREFIX       = self::OPTION_PREFIX . 'state_';
	private const TIMEOUT_PREFIX     = self::OPTION_PREFIX . 'timeout_';
	private const DIGEST_BYTES       = 52;
	private const CLEANUP_BATCH      = 20;
	private const MAX_RESERVATIONS   = 1000;
	private const MAX_WINDOW_SECONDS = DAY_IN_SECONDS;
	private const MAX_LOCK_TIMEOUT   = 10;

	/**
	 * Connections already offered cleanup this request.
	 *
	 * @var \WeakMap<object,bool>|null
	 */
	private static ?\WeakMap $cleanup_attempted = null;

	/**
	 * Atomically reserve one independently expiring slot.
	 *
	 * @param string $scope        Fixed caller scope.
	 * @param string $key          Non-identifying caller bucket key.
	 * @param int    $limit        Maximum active reservations.
	 * @param int    $window       Reservation lifetime in seconds.
	 * @param int    $clock_skew   Maximum accepted future timestamp skew.
	 * @param int    $lock_timeout Maximum database-lock wait in seconds.
	 * @return string|false Opaque reservation ID, or false when full.
	 * @throws \RuntimeException When parameters, durable state, or locking are invalid.
	 */
	public static function reserve(
		string $scope,
		string $key,
		int $limit,
		int $window,
		int $clock_skew,
		int $lock_timeout
	): string|false {
		$reserved = self::reserve_counted( $scope, $key, $limit, $window, $clock_skew, $lock_timeout );
		return false === $reserved ? false : $reserved['reservation'];
	}

	/**
	 * Atomically reserve one slot and report how many slots are now active.
	 *
	 * The count is read under the same lock as the write, so a caller that
	 * counts uses (not only failures) learns exactly how many remain.
	 *
	 * @param string $scope        Fixed caller scope.
	 * @param string $key          Non-identifying caller bucket key.
	 * @param int    $limit        Maximum active reservations.
	 * @param int    $window       Reservation lifetime in seconds.
	 * @param int    $clock_skew   Maximum accepted future timestamp skew.
	 * @param int    $lock_timeout Maximum database-lock wait in seconds.
	 * @return array{reservation:string,active:int}|false Opaque reservation ID
	 *         and active reservations including it, or false when full.
	 * @throws \RuntimeException When parameters, durable state, or locking are invalid.
	 */
	public static function reserve_counted(
		string $scope,
		string $key,
		int $limit,
		int $window,
		int $clock_skew,
		int $lock_timeout
	): array|false {
		self::validate_parameters( $scope, $key, $limit, $window, $clock_skew, $lock_timeout );
		self::maybe_cleanup();
		$digest = self::digest( $scope, $key );

		return self::with_store_lock(
			$lock_timeout,
			static function () use ( $digest, $limit, $window, $clock_skew ): array|false {
				self::assert_writes_allowed();
				$reservations = self::read_reservations( $digest, $limit, $window, $clock_skew );
				if ( count( $reservations ) >= $limit ) {
					return false;
				}
				$reservation                  = bin2hex( random_bytes( 16 ) );
				$reservations[ $reservation ] = time();
				self::write_reservations( $digest, $reservations, $window );
				return array(
					'reservation' => $reservation,
					'active'      => count( $reservations ),
				);
			}
		);
	}

	/**
	 * Count a bucket's active reservations without reserving, writing or locking.
	 *
	 * The state envelope is one row, so this reads a consistent snapshot. It is
	 * for reporting only: it never authorizes anything, and a concurrent
	 * reserve() or release() may change the count straight away.
	 *
	 * @param string $scope      Fixed caller scope.
	 * @param string $key        Non-identifying caller bucket key.
	 * @param int    $limit      Maximum active reservations.
	 * @param int    $window     Reservation lifetime in seconds.
	 * @param int    $clock_skew Maximum accepted future timestamp skew.
	 * @return int Active reservations.
	 * @throws \RuntimeException When parameters or durable state are invalid.
	 */
	public static function active_count(
		string $scope,
		string $key,
		int $limit,
		int $window,
		int $clock_skew
	): int {
		self::validate_parameters( $scope, $key, $limit, $window, $clock_skew, 0 );
		$raw = self::read_option( self::state_name( self::digest( $scope, $key ) ) );
		if ( null === $raw ) {
			return 0;
		}
		return count( self::active_reservations( self::decode_state( $raw ), $limit, $window, $clock_skew, time() ) );
	}

	/**
	 * Count active reservations for multiple buckets in one read-only batch without locking.
	 *
	 * @param string            $scope      Fixed caller scope.
	 * @param array<int,string> $keys       Non-identifying caller bucket keys.
	 * @param int               $limit      Maximum active reservations.
	 * @param int               $window     Reservation lifetime in seconds.
	 * @param int               $clock_skew Maximum accepted future timestamp skew.
	 * @return array<string,int> Active reservation count keyed by input key.
	 * @throws \RuntimeException When parameters or durable state are invalid.
	 */
	public static function active_counts(
		string $scope,
		array $keys,
		int $limit,
		int $window,
		int $clock_skew
	): array {
		if ( array() === $keys ) {
			return array();
		}

		$counts       = array();
		$name_to_keys = array();
		foreach ( $keys as $key ) {
			if ( isset( $counts[ $key ] ) ) {
				continue;
			}
			self::validate_parameters( $scope, $key, $limit, $window, $clock_skew, 0 );
			$counts[ $key ]                 = 0;
			$option_name                    = self::state_name( self::digest( $scope, $key ) );
			$name_to_keys[ $option_name ][] = $key;
		}

		global $wpdb;
		$now          = time();
		$option_names = array_keys( $name_to_keys );
		sort( $option_names, SORT_STRING );

		foreach ( array_chunk( $option_names, 100 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			Db::clear_error();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpdb has no array placeholder; $placeholders contains one %s per option name.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_name, option_value FROM %i WHERE option_name IN ({$placeholders})",
					self::options_table(),
					...$chunk
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( Db::has_error() || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'The abuse-control state could not be read.' );
			}
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || ! is_string( $row['option_name'] ?? null ) || ! is_string( $row['option_value'] ?? null ) ) {
					throw new \RuntimeException( 'The abuse-control state could not be read.' );
				}
				$matched_keys = $name_to_keys[ $row['option_name'] ] ?? null;
				if ( null === $matched_keys ) {
					continue;
				}
				$active = count( self::active_reservations( self::decode_state( $row['option_value'] ), $limit, $window, $clock_skew, $now ) );
				foreach ( $matched_keys as $matched_key ) {
					$counts[ $matched_key ] = $active;
				}
			}
		}

		return $counts;
	}

	/**
	 * Release only one successful request's reservation.
	 *
	 * @param string $scope        Fixed caller scope.
	 * @param string $key          Non-identifying caller bucket key.
	 * @param string $reservation  Opaque reservation ID returned by reserve().
	 * @param int    $limit        Maximum active reservations.
	 * @param int    $window       Reservation lifetime in seconds.
	 * @param int    $clock_skew   Maximum accepted future timestamp skew.
	 * @param int    $lock_timeout Maximum database-lock wait in seconds.
	 * @throws \RuntimeException When parameters, durable state, or locking are invalid.
	 */
	public static function release(
		string $scope,
		string $key,
		string $reservation,
		int $limit,
		int $window,
		int $clock_skew,
		int $lock_timeout
	): void {
		self::validate_parameters( $scope, $key, $limit, $window, $clock_skew, $lock_timeout );
		if ( 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $reservation ) ) {
			throw new \RuntimeException( 'The abuse-control reservation is invalid.' );
		}
		$digest = self::digest( $scope, $key );
		self::with_store_lock(
			$lock_timeout,
			static function () use ( $digest, $reservation, $limit, $window, $clock_skew ): void {
				self::assert_writes_allowed();
				$reservations = self::read_reservations( $digest, $limit, $window, $clock_skew );
				if ( ! isset( $reservations[ $reservation ] ) ) {
					return;
				}
				unset( $reservations[ $reservation ] );
				if ( array() === $reservations ) {
					self::delete_state( $digest );
					return;
				}
				self::write_reservations( $digest, $reservations, $window );
			}
		);
	}

	/**
	 * Remove a bounded batch of expired durable buckets.
	 *
	 * Timeout rows are only a cleanup index; the state envelope remains
	 * authoritative. Cleanup therefore rechecks each candidate under the fixed
	 * store mutex and repairs an early/stale timeout instead of deleting live
	 * reservations.
	 *
	 * @param int $limit Maximum timeout candidates to inspect.
	 * @throws \RuntimeException When candidates cannot be listed or the limit is invalid.
	 */
	public static function purge_expired( int $limit = self::CLEANUP_BATCH ): void {
		if ( $limit < 1 || $limit > 100 ) {
			throw new \RuntimeException( 'The abuse-control cleanup limit is invalid.' );
		}
		global $wpdb;
		$table = self::options_table();
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND option_value REGEXP %s AND CAST(option_value AS UNSIGNED) <= %d ORDER BY option_name LIMIT %d',
				$table,
				$wpdb->esc_like( self::TIMEOUT_PREFIX ) . '%',
				'^[0-9]{1,12}$',
				time(),
				$limit
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Expired abuse-control state could not be listed.' );
		}

		foreach ( $rows as $row ) {
			$name = is_array( $row ) && is_string( $row['option_name'] ?? null ) ? $row['option_name'] : '';
			if ( 1 !== preg_match( '/\A' . preg_quote( self::TIMEOUT_PREFIX, '/' ) . '([a-f0-9]{' . self::DIGEST_BYTES . '})\z/', $name, $match ) ) {
				continue;
			}
			$digest = $match[1];
			try {
				self::with_store_lock(
					0,
					static function () use ( $digest ): void {
						$raw = self::read_option( self::state_name( $digest ) );
						if ( null === $raw ) {
							self::delete_option( self::timeout_name( $digest ) );
							return;
						}
						$state = self::decode_state( $raw );
						if ( $state['expiresAt'] <= time() ) {
							self::delete_state( $digest );
							return;
						}
						self::write_option( self::timeout_name( $digest ), (string) $state['expiresAt'] );
					}
				);
			} catch ( \Throwable ) {
				continue;
			}
		}
	}

	/**
	 * Remove every durable abuse-control row during an explicitly approved purge.
	 *
	 * @throws \RuntimeException When the durable rows cannot be deleted.
	 */
	public static function purge_all(): void {
		self::with_store_lock(
			self::MAX_LOCK_TIMEOUT,
			static function (): void {
				global $wpdb;

				// This fixed marker deliberately sits outside OPTION_PREFIX. It
				// survives successful uninstall so a request that loaded the plugin
				// before deletion cannot recreate state after the bulk delete.
				self::write_option( self::PURGE_BARRIER, '1' );
				Db::clear_error();
				$deleted = $wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE option_name LIKE %s',
						self::options_table(),
						$wpdb->esc_like( self::OPTION_PREFIX ) . '%'
					)
				);
				if ( false === $deleted || Db::has_error() ) {
					// The barrier remains set so a failed purge stays fail closed and
					// can be retried without accepting new abuse-control writes.
					throw new \RuntimeException( 'Abuse-control state could not be purged.' );
				}
			}
		);
	}

	/**
	 * Clear a completed uninstall's fixed barrier after successful activation.
	 *
	 * The caller must hold the schema lifecycle mutex. The store mutex is nested
	 * inside it so activation and uninstall always use one lock order.
	 *
	 * @throws \RuntimeException When the barrier cannot be cleared safely.
	 */
	public static function activate(): void {
		self::with_store_lock(
			self::MAX_LOCK_TIMEOUT,
			static function (): void {
				self::delete_option( self::PURGE_BARRIER );
			}
		);
	}

	/**
	 * Return active reservations from one authoritative option row.
	 *
	 * @param string $digest     Site- and bucket-specific digest.
	 * @param int    $limit      Maximum active reservations.
	 * @param int    $window     Reservation lifetime in seconds.
	 * @param int    $clock_skew Maximum accepted future timestamp skew.
	 * @return array<string,int> Reservation ID to Unix timestamp.
	 * @throws \RuntimeException When durable state is malformed or unavailable.
	 */
	private static function read_reservations( string $digest, int $limit, int $window, int $clock_skew ): array {
		$raw = self::read_option( self::state_name( $digest ) );
		if ( null === $raw ) {
			return array();
		}
		$state  = self::decode_state( $raw );
		$now    = time();
		$active = self::active_reservations( $state, $limit, $window, $clock_skew, $now );
		if ( $state['expiresAt'] <= $now || array() === $active ) {
			self::delete_state( $digest );
			return array();
		}
		return $active;
	}

	/**
	 * Validate a decoded envelope and return its unexpired reservations.
	 *
	 * @param array{version:int,expiresAt:int,reservations:array<string,int>} $state      Decoded state envelope.
	 * @param int                                                             $limit      Maximum active reservations.
	 * @param int                                                             $window     Reservation lifetime in seconds.
	 * @param int                                                             $clock_skew Maximum accepted future timestamp skew.
	 * @param int                                                             $now        Current Unix timestamp.
	 * @return array<string,int> Reservation ID to Unix timestamp.
	 * @throws \RuntimeException When the reservations are malformed.
	 */
	private static function active_reservations( array $state, int $limit, int $window, int $clock_skew, int $now ): array {
		$reservations = $state['reservations'];
		if ( count( $reservations ) > $limit ) {
			throw new \RuntimeException( 'The abuse-control reservation count is invalid.' );
		}

		$active = array();
		foreach ( $reservations as $id => $timestamp ) {
			if ( ! is_string( $id )
				|| 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $id )
				|| ! is_int( $timestamp )
				|| $timestamp < 1
				|| $timestamp > $now + $clock_skew ) {
				throw new \RuntimeException( 'The abuse-control reservation state is invalid.' );
			}
			if ( $timestamp > $now - $window ) {
				$active[ $id ] = $timestamp;
			}
		}

		$expected_expiry = max( $reservations ) + $window;
		if ( $state['expiresAt'] !== $expected_expiry ) {
			throw new \RuntimeException( 'The abuse-control expiry is invalid.' );
		}
		return $state['expiresAt'] <= $now ? array() : $active;
	}

	/**
	 * Decode the strict cache-independent state envelope.
	 *
	 * @param string $raw Persisted JSON envelope.
	 * @return array{version:int,expiresAt:int,reservations:array<string,int>}
	 * @throws \RuntimeException When the envelope is malformed.
	 */
	private static function decode_state( string $raw ): array {
		try {
			$state = json_decode( $raw, true, 8, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The chained Throwable is internal diagnostic state and is never rendered.
			throw new \RuntimeException( 'The abuse-control state is malformed.', 0, $error );
		}
		if ( ! is_array( $state )
			|| array_is_list( $state )
			|| 3 !== count( $state )
			|| self::VERSION !== ( $state['version'] ?? null )
			|| ! is_int( $state['expiresAt'] ?? null )
			|| ! is_array( $state['reservations'] ?? null )
			|| array() === $state['reservations'] ) {
			throw new \RuntimeException( 'The abuse-control state is invalid.' );
		}
		return $state;
	}

	/**
	 * Persist one authoritative reservation envelope and its cleanup index.
	 *
	 * @param string            $digest       Site- and bucket-specific digest.
	 * @param array<string,int> $reservations Active reservations.
	 * @param int               $window       Reservation lifetime in seconds.
	 * @throws \RuntimeException When the state cannot be encoded or persisted.
	 */
	private static function write_reservations( string $digest, array $reservations, int $window ): void {
		$expires_at = max( $reservations ) + $window;
		try {
			$encoded = wp_json_encode(
				array(
					'version'      => self::VERSION,
					'expiresAt'    => $expires_at,
					'reservations' => $reservations,
				),
				JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			);
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The chained Throwable is internal diagnostic state and is never rendered.
			throw new \RuntimeException( 'The abuse-control state could not be encoded.', 0, $error );
		}
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'The abuse-control state could not be encoded.' );
		}

		// The cleanup index is written first. If the authoritative write fails,
		// cleanup later removes or repairs the harmless orphan/stale timeout.
		self::write_option( self::timeout_name( $digest ), (string) $expires_at );
		self::write_option( self::state_name( $digest ), $encoded );
	}

	/**
	 * Delete the authoritative state before its non-authoritative cleanup index.
	 *
	 * @param string $digest Site- and bucket-specific digest.
	 * @throws \RuntimeException When either durable row cannot be deleted.
	 */
	private static function delete_state( string $digest ): void {
		self::delete_option( self::state_name( $digest ) );
		self::delete_option( self::timeout_name( $digest ) );
	}

	/**
	 * Read one option row directly, bypassing every WordPress cache layer.
	 *
	 * @param string $name Exact option name.
	 * @throws \RuntimeException When the option cannot be read safely.
	 */
	private static function read_option( string $name ): ?string {
		global $wpdb;
		Db::clear_error();
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
				self::options_table(),
				$name
			)
		);
		if ( Db::has_error() || ( null !== $value && ! is_string( $value ) ) ) {
			throw new \RuntimeException( 'The abuse-control state could not be read.' );
		}
		return $value;
	}

	/**
	 * Upsert one non-autoloaded option row without consulting option caches.
	 *
	 * @param string $name  Exact option name.
	 * @param string $value Scalar option value.
	 * @throws \RuntimeException When the option cannot be persisted.
	 */
	private static function write_option( string $name, string $value ): void {
		global $wpdb;
		Db::clear_error();
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)',
				self::options_table(),
				$name,
				$value,
				'no'
			)
		);
		if ( false === $written || Db::has_error() ) {
			throw new \RuntimeException( 'The abuse-control state could not be stored.' );
		}
	}

	/**
	 * Delete one option row directly without treating an absent row as failure.
	 *
	 * @param string $name Exact option name.
	 * @throws \RuntimeException When the delete cannot be completed safely.
	 */
	private static function delete_option( string $name ): void {
		global $wpdb;
		Db::clear_error();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name = %s',
				self::options_table(),
				$name
			)
		);
		if ( false === $deleted || Db::has_error() ) {
			throw new \RuntimeException( 'The abuse-control state could not be deleted.' );
		}
	}

	/**
	 * Fail closed while an uninstall purge barrier exists.
	 *
	 * @throws \RuntimeException When uninstall has begun or the marker cannot be read.
	 */
	private static function assert_writes_allowed(): void {
		if ( null !== self::read_option( self::PURGE_BARRIER ) ) {
			throw new \RuntimeException( 'The abuse-control store is unavailable during uninstall.' );
		}
	}

	/**
	 * Execute one bounded state transition under the fixed site store mutex.
	 *
	 * A single mutex is deliberate: uninstall sets its persistent barrier and
	 * deletes every bucket under the same lock, so no already-running transition
	 * can write after the delete. Callbacks contain only bounded direct database
	 * work; no network, filesystem, or domain operation runs while it is held.
	 *
	 * @template T
	 * @param int      $timeout  Maximum lock wait in seconds.
	 * @param callable $callback Bounded state transition executed while locked.
	 * @return mixed Callback result.
	 * @phpstan-param callable():T $callback
	 * @phpstan-return T
	 * @throws \RuntimeException When the lock cannot be acquired.
	 */
	private static function with_store_lock( int $timeout, callable $callback ): mixed {
		return Db::with_advisory_lock(
			self::store_lock_name(),
			$timeout,
			$callback,
			static function (): never {
				throw new \RuntimeException( 'The abuse-control lock is unavailable.' );
			},
			static function (): void {
				self::report_internal_error( 'lock_release_failed' );
			},
			true
		);
	}

	/**
	 * Build the fixed database- and site-specific store-mutex name.
	 *
	 * @throws \RuntimeException When the database identity is unavailable.
	 */
	private static function store_lock_name(): string {
		global $wpdb;
		$context = self::database_identity()
			. "\0" . (string) $wpdb->prefix
			. "\0" . (string) get_current_blog_id()
			. "\0store";
		return 'clm_abuse_' . substr( hash( 'sha256', $context ), 0, self::DIGEST_BYTES );
	}

	/**
	 * Build a site-, database-, scope-, and bucket-specific digest.
	 *
	 * @param string $scope Fixed caller scope.
	 * @param string $key   Non-identifying caller bucket key.
	 */
	private static function digest( string $scope, string $key ): string {
		global $wpdb;
		$context = self::database_identity()
			. "\0" . (string) $wpdb->prefix
			. "\0" . (string) get_current_blog_id()
			. "\0" . $scope
			. "\0" . $key;
		return substr( hash( 'sha256', $context ), 0, self::DIGEST_BYTES );
	}

	/**
	 * Read and validate the selected database identity for lock separation.
	 *
	 * @throws \RuntimeException When the selected database cannot be identified safely.
	 */
	private static function database_identity(): string {
		global $wpdb;
		Db::clear_error();
		$database = $wpdb->get_var( 'SELECT DATABASE()' );
		if ( Db::has_error()
			|| ! is_string( $database )
			|| '' === $database
			|| trim( $database ) !== $database
			|| strlen( $database ) > 64
			|| 1 !== preg_match( '//u', $database )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $database ) ) {
			throw new \RuntimeException( 'The abuse-control database identity is unavailable.' );
		}
		return $database;
	}

	/**
	 * Return the current site's options table.
	 *
	 * @throws \RuntimeException When the options-table identifier is invalid.
	 */
	private static function options_table(): string {
		global $wpdb;
		$table = isset( $wpdb->options ) && is_string( $wpdb->options ) && '' !== $wpdb->options
			? $wpdb->options
			: (string) $wpdb->prefix . 'options';
		if ( strlen( $table ) > 191 || 1 !== preg_match( '/\A[A-Za-z0-9_$]+\z/', $table ) ) {
			throw new \RuntimeException( 'The abuse-control options table is unavailable.' );
		}
		return $table;
	}

	/**
	 * Validate fixed caller parameters before deriving database names.
	 *
	 * @param string $scope        Fixed caller scope.
	 * @param string $key          Non-identifying caller bucket key.
	 * @param int    $limit        Maximum active reservations.
	 * @param int    $window       Reservation lifetime in seconds.
	 * @param int    $clock_skew   Maximum accepted future timestamp skew.
	 * @param int    $lock_timeout Maximum database-lock wait in seconds.
	 * @throws \RuntimeException When any parameter falls outside its fixed bounds.
	 */
	private static function validate_parameters( string $scope, string $key, int $limit, int $window, int $clock_skew, int $lock_timeout ): void {
		if ( 1 !== preg_match( '/\A[a-z0-9._:-]{1,64}\z/', $scope )
			|| 1 !== preg_match( '/\A[A-Za-z0-9._:-]{1,160}\z/', $key )
			|| $limit < 1
			|| $limit > self::MAX_RESERVATIONS
			|| $window < 1
			|| $window > self::MAX_WINDOW_SECONDS
			|| $clock_skew < 0
			|| $clock_skew > $window
			|| $lock_timeout < 0
			|| $lock_timeout > self::MAX_LOCK_TIMEOUT ) {
			throw new \RuntimeException( 'The abuse-control parameters are invalid.' );
		}
	}

	/** Offer one bounded cleanup pass per wpdb connection/request. */
	private static function maybe_cleanup(): void {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return;
		}
		self::$cleanup_attempted ??= new \WeakMap();
		if ( isset( self::$cleanup_attempted[ $wpdb ] ) ) {
			return;
		}
		self::$cleanup_attempted[ $wpdb ] = true;
		try {
			self::purge_expired();
		} catch ( \Throwable ) {
			self::report_internal_error( 'cleanup_failed' );
		}
	}

	/**
	 * Report a fixed internal failure without changing the caller's response.
	 *
	 * @param string $code Fixed internal diagnostic code.
	 */
	private static function report_internal_error( string $code ): void {
		try {
			do_action( 'clm_overseer_internal_error', 'abuse_control_store', $code );
		} catch ( \Throwable ) {
			return;
		}
	}

	/**
	 * Return the authoritative option name for a digest.
	 *
	 * @param string $digest Site- and bucket-specific digest.
	 */
	private static function state_name( string $digest ): string {
		return self::STATE_PREFIX . $digest;
	}

	/**
	 * Return the cleanup-index option name for a digest.
	 *
	 * @param string $digest Site- and bucket-specific digest.
	 */
	private static function timeout_name( string $digest ): string {
		return self::TIMEOUT_PREFIX . $digest;
	}
}
