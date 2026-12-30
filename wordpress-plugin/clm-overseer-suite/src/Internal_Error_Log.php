<?php
/**
 * Privacy-safe record of internal errors.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Leaves a trace of every clm_overseer_internal_error.
 *
 * Nothing listened to that action before, so a failure such as every Settings
 * save being refused showed people only "The request could not be completed."
 * and left nothing in any log. Each error now writes one line to the PHP error
 * log and, at most every ten minutes per kind of error, one row on the Audit
 * Log screen, which administrators can read without server access.
 *
 * Only the stage (where it failed) and the source (the error's class, plus a
 * database cause category) are recorded, reduced to short codes. Messages,
 * request data, names and database error text, which can quote row data, are
 * never recorded.
 */
final class Internal_Error_Log {
	/** Most errors one request records, so a failing loop cannot flood the log. */
	private const MAX_PER_REQUEST = 20;

	/** Seconds between Audit Log rows for the same stage and source. */
	private const AUDIT_INTERVAL = 600;

	/** Longest stage or source kept. */
	private const CODE_LIMIT = 120;

	/**
	 * Stage and source pairs already recorded in this request.
	 *
	 * @var array<string,true>
	 */
	private static array $seen = array();

	/**
	 * Whether the listener is registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Whether a record is in progress, so recording cannot recurse.
	 *
	 * @var bool
	 */
	private static bool $recording = false;

	/** Listen for internal errors once. */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'clm_overseer_internal_error', array( self::class, 'record' ), 10, 2 );
	}

	/**
	 * Describe an error for the action without its message: the short class
	 * name, plus the cause category of a failed database write.
	 *
	 * @param \Throwable $error Caught error.
	 * @return string For example "Database_Write_Failed:wpdb_refused".
	 */
	public static function source( \Throwable $error ): string {
		$name = self::short_class( get_class( $error ) );
		return $error instanceof Domain\Database_Write_Failed ? $name . ':' . $error->category() : $name;
	}

	/**
	 * Record one internal error. It never throws.
	 *
	 * @param mixed $stage  Where it failed, such as "authenticated_rest".
	 * @param mixed $source What failed, such as "Database_Write_Failed:wpdb_refused".
	 */
	public static function record( mixed $stage = '', mixed $source = '' ): void {
		if ( self::$recording ) {
			return;
		}
		self::$recording = true;
		try {
			$stage  = self::code( $stage );
			$source = self::code( $source );
			$key    = $stage . '|' . $source;
			if ( isset( self::$seen[ $key ] ) || count( self::$seen ) >= self::MAX_PER_REQUEST ) {
				return;
			}
			self::$seen[ $key ] = true;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Deliberate operational record of short codes only.
			error_log( sprintf( 'Congregation Assistant internal error: stage=%s source=%s', $stage, $source ) );
			self::audit( $stage, $source );
		} catch ( \Throwable ) {
			// Recording one failure must never cause another.
			return;
		} finally {
			self::$recording = false;
		}
	}

	/** Forget the errors recorded in this request (tests and long-running processes). */
	public static function reset(): void {
		self::$seen      = array();
		self::$recording = false;
	}

	/**
	 * Add a throttled Audit Log row.
	 *
	 * @param string $stage  Normalized stage.
	 * @param string $source Normalized source.
	 */
	private static function audit( string $stage, string $source ): void {
		$throttle = 'clm_internal_error_' . md5( $stage . '|' . $source );
		if ( false !== get_transient( $throttle ) ) {
			return;
		}
		set_transient( $throttle, 1, self::AUDIT_INTERVAL );
		Audit::log(
			'system.internal_error',
			'system',
			null,
			null,
			'failure',
			array(
				'stage'  => $stage,
				'source' => $source,
			)
		);
	}

	/**
	 * Reduce a value to a short code. A namespaced class keeps its last
	 * segment. Anything else holding more than letters, digits and "_.:-",
	 * such as text with a space or an email address, becomes "unrecognized"
	 * rather than being filtered, so no part of it survives. A run of five or
	 * more digits, such as a user or row ID, becomes "N".
	 *
	 * @param mixed $value Untrusted stage or source.
	 */
	private static function code( mixed $value ): string {
		$value = is_scalar( $value ) ? self::short_class( (string) $value ) : '';
		if ( '' === $value ) {
			return 'unknown';
		}
		if ( 1 === preg_match( '/[^A-Za-z0-9_.:-]/', $value ) ) {
			return 'unrecognized';
		}
		return substr( (string) preg_replace( '/\d{5,}/', 'N', $value ), 0, self::CODE_LIMIT );
	}

	/**
	 * The last segment of a namespaced class name.
	 *
	 * @param string $name Class name.
	 */
	private static function short_class( string $name ): string {
		$position = strrpos( $name, '\\' );
		return false === $position ? $name : substr( $name, $position + 1 );
	}
}
