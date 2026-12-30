<?php
/**
 * Browser-session policy and first-run access bootstrap.
 *
 * Sensitive operations rely on WordPress cookie authentication, request
 * nonces, endpoint capabilities, and authoritative group scope. Sites that
 * require MFA should enforce it when WordPress establishes the login session.
 * A brand-new empty installation retains a separate one-time bootstrap path
 * bound to its accountable activating operator's exact browser session.
 *
 * @package CLM_Overseer_Suite
 */

namespace CLM\OverseerSuite;

defined( 'ABSPATH' ) || exit;

/** Enforce browser-session access and protect one-time setup ownership. */
final class Sensitive_Access {
	private const BOOTSTRAP_TTL = HOUR_IN_SECONDS;

	/** Keep overseer access browser-session-only. */
	public static function register(): void {
		add_filter( 'wp_is_application_passwords_available_for_user', array( self::class, 'disable_application_passwords' ), 10, 2 );
	}

	/**
	 * Create the pending marker bound to the current activating session.
	 *
	 * @param int $user_id Accountable activating or legacy-recovery operator.
	 * @return array{user_id:int,status:string,session:string,expires_at:int} Pending state.
	 * @throws \RuntimeException When the current user/session cannot own setup.
	 */
	public static function first_run_bootstrap_state( int $user_id ): array {
		clean_user_cache( $user_id );
		if (
			$user_id <= 0
			|| get_current_user_id() !== $user_id
			|| ! user_can( $user_id, Capabilities::MANAGE_ACCESS )
			|| ! self::transport_is_secure()
			|| ! self::has_valid_cookie_session( $user_id )
		) {
			throw new \RuntimeException( 'The current operator cannot own first-run setup.' );
		}
		return array(
			'user_id'    => $user_id,
			'status'     => 'pending',
			'session'    => self::session_digest( $user_id, 'bootstrap' ),
			'expires_at' => time() + self::BOOTSTRAP_TTL,
		);
	}

	/** Bind a non-authorizing legacy marker when its audited operator returns. */
	public static function maybe_bind_legacy_bootstrap(): void {
		if ( ! self::transport_is_secure() ) {
			return;
		}
		$user_id = get_current_user_id();
		if (
			$user_id <= 0
			|| ! self::has_valid_cookie_session( $user_id )
			|| ! current_user_can( Capabilities::MANAGE_ACCESS )
		) {
			return;
		}
		$user = wp_get_current_user();
		if (
			true !== ( $user->caps[ Capabilities::MANAGE_ACCESS ] ?? false )
			|| true !== ( $user->caps[ Capabilities::MANAGE_SECURITY ] ?? false )
		) {
			return;
		}
		try {
			$lock_name = self::bootstrap_lock_name();
		} catch ( \Throwable $error ) {
			return;
		}
		if ( ! self::acquire_database_lock( $lock_name ) ) {
			return;
		}

		$bound = false;
		try {
			$state = get_option( Installer::BOOTSTRAP_ACCESS_OPTION, null );
			if (
				! is_array( $state )
				|| array( 'user_id', 'status' ) !== array_keys( $state )
				|| $user_id !== $state['user_id']
				|| 'awaiting_actor' !== $state['status']
				|| ! Installer::bootstrap_access_is_unconfigured()
			) {
				return;
			}
			$pending = self::first_run_bootstrap_state( $user_id );
			if ( false === Audit::log( 'sensitive.bootstrap_legacy_binding_started', 'wp_session', (string) $user_id, null, 'success' ) ) {
				return;
			}
			update_option( Installer::BOOTSTRAP_ACCESS_OPTION, $pending, false );
			$bound = get_option( Installer::BOOTSTRAP_ACCESS_OPTION, null ) === $pending;
		} catch ( \Throwable $error ) {
			$bound = false;
		} finally {
			self::release_database_lock( $lock_name );
		}
		if ( $bound ) {
			self::audit( 'sensitive.bootstrap_legacy_bound', 'success' );
		}
	}

	/**
	 * Whether the current exact session still owns unfinished first-run setup.
	 *
	 * @param int $user_id WordPress user identifier.
	 */
	public static function is_first_run_bootstrap_session( int $user_id ): bool {
		if (
			$user_id <= 0
			|| get_current_user_id() !== $user_id
			|| ! self::transport_is_secure()
			|| ! self::has_valid_cookie_session( $user_id )
		) {
			return false;
		}
		try {
			$state = get_option( Installer::BOOTSTRAP_ACCESS_OPTION, null );
			$now   = time();
			return (
				self::is_pending_bootstrap_state( $state, $user_id, $now )
				|| self::is_current_bootstrap_state( $state, $user_id, $now )
			) && Installer::bootstrap_user_has_no_scope_history( $user_id );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Require the secure WordPress browser session that authorized the request.
	 *
	 * REST and admin-post callers must still enforce their request nonce,
	 * capability, and group scope independently.
	 */
	public static function require_browser_session(): true|\WP_Error {
		if ( ! self::transport_is_secure() ) {
			return new \WP_Error(
				'clm_https_required',
				__( 'Sensitive access requires HTTPS.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! is_user_logged_in() ) {
			return new \WP_Error(
				'clm_authentication_required',
				__( 'Authentication is required.', 'clm-overseer-suite' ),
				array( 'status' => 401 )
			);
		}
		if ( ! self::has_valid_cookie_session( $user_id ) ) {
			return new \WP_Error(
				'clm_cookie_session_required',
				__( 'This action requires your current WordPress browser login.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		$bootstrap_requirement = self::bootstrap_session_requirement( $user_id );
		if ( is_wp_error( $bootstrap_requirement ) ) {
			return $bootstrap_requirement;
		}
		if ( $bootstrap_requirement && ! self::is_first_run_bootstrap_session( $user_id ) ) {
			return new \WP_Error(
				'clm_bootstrap_session_required',
				__( 'Finish first-run setup in the same WordPress browser session that activated the plugin.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Disable easy long-lived API credentials for overseer accounts.
	 *
	 * @param bool     $available Current availability state.
	 * @param \WP_User $user      User being checked.
	 * @return bool Filtered availability state.
	 */
	public static function disable_application_passwords( bool $available, \WP_User $user ): bool {
		return user_can( $user, Capabilities::ACCESS_CONSOLE )
			|| user_can( $user, Capabilities::ACCESS )
			|| user_can( $user, Capabilities::MANAGE_ACCESS )
			? false
			: $available;
	}

	/**
	 * Consume the one-time setup grant after the first overseer scope is saved.
	 *
	 * Scope history also blocks reuse if this best-effort durable write fails.
	 *
	 * @param int $scope_user_id Overseer whose authoritative scope was saved.
	 * @return bool Whether the bootstrap is durably consumed.
	 */
	public static function consume_first_run_bootstrap( int $scope_user_id ): bool {
		try {
			$lock_name = self::bootstrap_lock_name();
		} catch ( \Throwable $error ) {
			return false;
		}
		if ( ! self::acquire_database_lock( $lock_name ) ) {
			return false;
		}

		$consumed_ok = false;
		try {
			$state = get_option( Installer::BOOTSTRAP_ACCESS_OPTION, null );
			if (
				is_array( $state )
				&& array( 'user_id', 'status' ) === array_keys( $state )
				&& $scope_user_id === $state['user_id']
				&& 'consumed' === $state['status']
			) {
				return true;
			}
			if (
				! is_array( $state )
				|| ! self::is_consumable_bootstrap_state( $state )
				|| ( $state['user_id'] ?? null ) !== $scope_user_id
				|| ! Installer::bootstrap_user_has_scope_history( $scope_user_id )
			) {
				return false;
			}
			$consumed = array(
				'user_id' => $state['user_id'],
				'status'  => 'consumed',
			);
			update_option( Installer::BOOTSTRAP_ACCESS_OPTION, $consumed, false );
			$consumed_ok = get_option( Installer::BOOTSTRAP_ACCESS_OPTION, null ) === $consumed;
		} catch ( \Throwable $error ) {
			$consumed_ok = false;
		} finally {
			self::release_database_lock( $lock_name );
		}
		if ( $consumed_ok ) {
			self::audit( 'sensitive.bootstrap_consumed', 'success' );
		} else {
			self::audit( 'sensitive.bootstrap_consumption_failed', 'failure' );
		}
		return $consumed_ok;
	}

	/**
	 * Whether a durable first-run state is pending for this exact user.
	 *
	 * @param mixed $state   Stored bootstrap state.
	 * @param int   $user_id Current WordPress user identifier.
	 * @param int   $now     Current server timestamp.
	 */
	private static function is_pending_bootstrap_state( mixed $state, int $user_id, int $now ): bool {
		if (
			! is_array( $state )
			|| array( 'user_id', 'status', 'session', 'expires_at' ) !== array_keys( $state )
			|| $user_id !== $state['user_id']
			|| 'pending' !== $state['status']
			|| ! is_string( $state['session'] )
			|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $state['session'] )
			|| ! is_int( $state['expires_at'] )
			|| $state['expires_at'] <= $now
			|| $state['expires_at'] > $now + self::BOOTSTRAP_TTL
		) {
			return false;
		}
		return hash_equals( $state['session'], self::session_digest( $user_id, 'bootstrap' ) );
	}

	/**
	 * Whether a strictly shaped setup marker may transition to consumed.
	 *
	 * @param mixed $state Stored bootstrap state.
	 */
	private static function is_consumable_bootstrap_state( mixed $state ): bool {
		if ( ! is_array( $state ) || ! is_int( $state['user_id'] ?? null ) || $state['user_id'] <= 0 ) {
			return false;
		}
		if ( array( 'user_id', 'status' ) === array_keys( $state ) ) {
			return 'awaiting_actor' === $state['status'];
		}
		return array( 'user_id', 'status', 'session', 'expires_at' ) === array_keys( $state )
			&& in_array( $state['status'], array( 'pending', 'in_progress' ), true )
			&& is_string( $state['session'] )
			&& 1 === preg_match( '/\A[0-9a-f]{64}\z/', $state['session'] )
			&& is_int( $state['expires_at'] );
	}

	/**
	 * Whether an in-progress first-run state remains bound to this session.
	 *
	 * @param mixed $state   Stored bootstrap state.
	 * @param int   $user_id Current WordPress user identifier.
	 * @param int   $now     Current server timestamp.
	 */
	private static function is_current_bootstrap_state( mixed $state, int $user_id, int $now ): bool {
		if (
			! is_array( $state ) ||
			array( 'user_id', 'status', 'session', 'expires_at' ) !== array_keys( $state ) ||
			$user_id !== $state['user_id'] ||
			'in_progress' !== $state['status'] ||
			! is_string( $state['session'] ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $state['session'] ) ||
			! is_int( $state['expires_at'] ) || $state['expires_at'] <= $now || $state['expires_at'] > $now + self::BOOTSTRAP_TTL
		) {
			return false;
		}
		return hash_equals( $state['session'], self::session_digest( $user_id, 'bootstrap' ) );
	}

	/**
	 * Whether an unexpired setup window must remain bound to its original session.
	 *
	 * Once the one-hour setup window expires, the accountable WordPress account
	 * can recover through a new authenticated browser session instead of needing
	 * a separate plugin-local password challenge.
	 *
	 * @param int $user_id Current WordPress user identifier.
	 */
	private static function bootstrap_session_requirement( int $user_id ): bool|\WP_Error {
		try {
			$state = get_option( Installer::BOOTSTRAP_ACCESS_OPTION, null );
			if ( null === $state ) {
				return false;
			}
			if ( is_array( $state ) && array( 'user_id', 'status' ) === array_keys( $state ) ) {
				if ( ! is_int( $state['user_id'] ) || $state['user_id'] <= 0 ) {
					return self::bootstrap_state_error();
				}
				if ( 'consumed' === $state['status'] ) {
					return false;
				}
				if ( 'awaiting_actor' === $state['status'] ) {
					// A CLI marker grants no authority. If setup data was imported
					// before the operator returned in a browser, the marker can no
					// longer be bound and must not become a permanent deny state.
					return false;
				}
				return self::bootstrap_state_error();
			}
			if (
				! is_array( $state )
				|| array( 'user_id', 'status', 'session', 'expires_at' ) !== array_keys( $state )
				|| ! is_int( $state['user_id'] )
				|| $state['user_id'] <= 0
				|| ! in_array( $state['status'], array( 'pending', 'in_progress' ), true )
				|| ! is_string( $state['session'] )
				|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $state['session'] )
				|| ! is_int( $state['expires_at'] )
				|| $state['expires_at'] <= 0
			) {
				return self::bootstrap_state_error();
			}
			if ( $user_id !== $state['user_id'] ) {
				return false;
			}

			$now = time();
			if ( $state['expires_at'] <= $now ) {
				return false;
			}
			if ( $state['expires_at'] > $now + self::BOOTSTRAP_TTL ) {
				return self::bootstrap_state_error();
			}

			$scope_count = Installer::bootstrap_user_scope_history_count( $user_id );
			if ( null === $scope_count ) {
				return self::bootstrap_state_error();
			}
			return 0 === $scope_count;
		} catch ( \Throwable $error ) {
			return self::bootstrap_state_error();
		}
	}

	/** Return one generic fail-closed bootstrap-state error. */
	private static function bootstrap_state_error(): \WP_Error {
		return new \WP_Error(
			'clm_bootstrap_state_unavailable',
			__( 'First-run access state could not be verified. Retry after the site administrator checks the WordPress database.', 'clm-overseer-suite' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Confirm that WordPress accepts the current logged-in cookie for one user.
	 *
	 * A raw session token alone is not enough because the stored session may
	 * have been revoked after WordPress initialized the current request.
	 *
	 * @param int $user_id Expected WordPress user identifier.
	 */
	private static function has_valid_cookie_session( int $user_id ): bool {
		return $user_id > 0
			&& '' !== wp_get_session_token()
			&& (int) wp_validate_auth_cookie( '', 'logged_in' ) === $user_id;
	}

	/**
	 * Derive a purpose-separated digest of the current login session.
	 *
	 * @param int    $user_id WordPress user identifier.
	 * @param string $purpose Digest purpose.
	 * @return string Session digest.
	 * @throws \RuntimeException When no cookie session exists.
	 */
	private static function session_digest( int $user_id, string $purpose ): string {
		$session = wp_get_session_token();
		if ( '' === $session ) {
			throw new \RuntimeException( 'A WordPress cookie session is required.' );
		}
		return self::session_token_digest( $user_id, $purpose, $session );
	}

	/**
	 * Derive a purpose-separated digest without retaining a raw session token.
	 *
	 * @param int    $user_id WordPress user identifier.
	 * @param string $purpose Digest purpose.
	 * @param string $session Raw current session token.
	 * @throws \RuntimeException When the raw session token is empty.
	 */
	private static function session_token_digest( int $user_id, string $purpose, string $session ): string {
		if ( '' === $session ) {
			throw new \RuntimeException( 'A WordPress cookie session is required.' );
		}
		$secret = hash_hkdf( 'sha256', Crypto::token_key_material(), 32, 'clm/sensitive-session/v1', '' );
		return hash_hmac( 'sha256', $purpose . "\0" . $user_id . "\0" . $session, $secret );
	}

	/** Derive one site-wide advisory-lock name for bootstrap state transitions. */
	private static function bootstrap_lock_name(): string {
		$secret = hash_hkdf( 'sha256', Crypto::token_key_material(), 32, 'clm/bootstrap-lock/v1', '' );
		return 'clm:bootstrap:' . substr( hash_hmac( 'sha256', 'state', $secret ), 0, 32 );
	}

	/**
	 * Serialize bootstrap state transitions.
	 *
	 * @param string $name Opaque advisory-lock name.
	 * @return bool Whether the lock was acquired.
	 */
	private static function acquire_database_lock( string $name ): bool {
		global $wpdb;
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', substr( $name, 0, 64 ) ) );
		return '1' === (string) $result;
	}

	/**
	 * Release a previously acquired bootstrap-state lock.
	 *
	 * @param string $name Opaque advisory-lock name.
	 */
	private static function release_database_lock( string $name ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', substr( $name, 0, 64 ) ) );
	}

	/** Return whether transport is HTTPS or the strict local Studio exception applies. */
	private static function transport_is_secure(): bool {
		return Security_Hardening::request_is_https()
			|| Security_Hardening::insecure_local_development_allowed();
	}

	/**
	 * Record a privacy-minimized bootstrap event.
	 *
	 * @param string $action  Audit action.
	 * @param string $outcome Audit outcome.
	 */
	private static function audit( string $action, string $outcome ): void {
		Audit::log( $action, 'wp_session', (string) get_current_user_id(), null, $outcome, array() );
	}
}
