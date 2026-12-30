<?php
/**
 * Privacy-preserving public emergency and visiting-speaker forms.
 *
 * Invite secrets exist only in URL fragments and are exchanged once for a
 * short-lived, invite-bound HttpOnly cookie. Public payloads are encrypted in
 * the browser before they cross the application boundary, validated after
 * transport decryption, and encrypted again with the plugin data key before
 * they are committed to the database.
 *
 * @package CLM_Overseer_Suite
 */

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Emergency;
use CLM\OverseerSuite\Domain\Emergency_Info_Request;
use CLM\OverseerSuite\Domain\Public_Talks;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/** Serve encrypted, invitation-bound public forms with minimal disclosure. */
final class Public_Forms {
	private const REST_NAMESPACE                 = 'clm/v1';
	private const QUERY_VAR                      = 'clm_public_form';
	private const PURPOSE_EMERGENCY              = 'emergency';
	private const PURPOSE_TALK                   = 'talk';
	private const SESSION_TTL                    = 15 * MINUTE_IN_SECONDS;
	private const TOKEN_BYTES                    = 32;
	private const CSRF_BYTES                     = 32;
	private const TRANSPORT_INFO                 = 'clm-public-form-transport-v1';
	private const TRANSPORT_ALG                  = 'A256GCM-HKDF-SHA256';
	private const TRANSPORT_PURPOSE              = 'public_session_transport';
	private const CONSENT_VERSION                = 'emergency-consent-wp-v1';
	private const MAX_SESSION_BODY               = 4096;
	private const MAX_EMERGENCY_BODY             = 96 * 1024;
	private const MAX_TALK_BODY                  = 32 * 1024;
	private const MAX_TRANSPORT_PLAINTEXT        = 64 * 1024;
	private const MAX_MEDIA_BODY                 = 16 * MB_IN_BYTES;
	private const MAX_MEDIA_TRANSPORT_PLAINTEXT  = 12 * MB_IN_BYTES;
	private const MAX_ACTIVE_SESSIONS_PER_INVITE = 3;
	private const MAX_ATTEMPTS_PER_SESSION       = 10;
	private const MAX_EXTENSIONS_PER_SESSION     = 10;
	private const MAX_SESSION_LIFETIME           = self::SESSION_TTL * ( self::MAX_EXTENSIONS_PER_SESSION + 1 );
	// An extension must add at least this much time. The form offers one only in
	// a session's last five minutes; a call with more than SESSION_TTL minus this
	// left (ten minutes) is answered without counting or extending anything.
	private const MIN_EXTENSION_GAIN             = 5 * MINUTE_IN_SECONDS;
	private const SESSION_EXTEND_FAILURE_LIMIT   = 5;
	private const SESSION_EXCHANGE_FAILURE_LIMIT = 20;
	private const ABUSE_CONTROL_WINDOW           = 15 * MINUTE_IN_SECONDS;
	private const ABUSE_CONTROL_LOCK_TIMEOUT     = 3;
	private const ABUSE_CONTROL_CLOCK_SKEW       = 5 * MINUTE_IN_SECONDS;
	private const TALK_PUBLIC_STATUSES           = array( 'invited', 'confirmed' );
	private const FORM_PATHS                     = array(
		self::PURPOSE_EMERGENCY => '/clm/emergency/',
		self::PURPOSE_TALK      => '/clm/talk-confirmation/',
	);
	private const SECURITY_AUDIT_CATEGORIES      = array(
		'post_commit_listener_failed',
		'session_attempt_rollback_failed',
		'session_exchange_rejected',
		'session_exchange_rollback_failed',
		'session_exchange_throttled',
		'session_extend_rejected',
		'session_extend_rollback_failed',
		'session_extend_throttled',
		'submission_rejected',
		'submission_rollback_failed',
		'talk_media_rejected',
		'talk_media_rollback_failed',
	);
	private const REQUIRED_SUBMISSION_AUDITS     = array(
		'clm_public_emergency_record_saved'       => array( 'emergency.public_record_saved', 'emergency_family' ),
		'clm_public_emergency_deletion_requested' => array( 'emergency.public_deletion_requested', 'emergency_family' ),
		'clm_public_talk_confirmation_saved'      => array( 'talk.public_confirmation_received', 'public_talk' ),
	);

	/**
	 * Cryptographic service for transport and persisted payload encryption.
	 *
	 * @var Crypto
	 */
	private Crypto $crypto;

	/**
	 * Construct the public-form service.
	 *
	 * @param Crypto $crypto Configured cryptographic service.
	 */
	public function __construct( Crypto $crypto ) {
		$this->crypto = $crypto;
	}

	/**
	 * Register all hooks. The plugin bootstrap should call this once.
	 *
	 * @param Crypto $crypto Configured cryptographic service.
	 * @return self Registered public-form service.
	 */
	public static function register( Crypto $crypto ): self {
		$service = new self( $crypto );
		add_action( 'init', array( self::class, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( self::class, 'add_query_var' ) );
		add_action( 'template_redirect', array( $service, 'prepare_public_page' ), 0 );
		add_filter( 'template_include', array( $service, 'select_template' ), 99 );
		add_filter( 'a8c_show_coming_soon_page', array( self::class, 'filter_coming_soon_page' ), PHP_INT_MAX );
		add_action( 'rest_api_init', array( $service, 'register_rest_routes' ) );
		add_filter( 'rest_post_dispatch', array( $service, 'secure_rest_response' ), 10, 3 );
		add_action( 'clm_public_forms_security_event', array( self::class, 'audit_security_event' ), 10, 2 );
		return $service;
	}

	/** Rewrite rules are public for the activation hook to register before flushing. */
	public static function add_rewrite_rules(): void {
		add_rewrite_rule( '^clm/emergency/?$', 'index.php?' . self::QUERY_VAR . '=emergency', 'top' );
		add_rewrite_rule( '^clm/talk-confirmation/?$', 'index.php?' . self::QUERY_VAR . '=talk', 'top' );
	}

	/**
	 * Register the standalone-form public query variable.
	 *
	 * @param array<int,string> $vars Public query variables.
	 * @return array<int,string> Public query variables with the CLM form key.
	 */
	public static function add_query_var( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Build a fragment-token invite URL without putting the secret in a query string.
	 *
	 * @param string $raw_token Base64url invitation secret.
	 * @return string Canonical emergency-form URL.
	 */
	public static function emergency_invite_url( string $raw_token ): string {
		return self::secure_invite_url( self::FORM_PATHS[ self::PURPOSE_EMERGENCY ], $raw_token );
	}

	/**
	 * Build a fragment-token visiting-speaker invite URL.
	 *
	 * @param string $raw_token Base64url invitation secret.
	 * @return string Canonical talk-confirmation URL.
	 */
	public static function talk_invite_url( string $raw_token ): string {
		return self::secure_invite_url( self::FORM_PATHS[ self::PURPOSE_TALK ], $raw_token );
	}

	/**
	 * Never issue a fragment secret onto a non-canonical or HTTP origin.
	 *
	 * @param string $path      Canonical site-relative form path.
	 * @param string $raw_token Base64url invitation secret.
	 * @return string Canonical fragment-token URL.
	 * @throws RuntimeException When HTTPS or the secret format is invalid.
	 */
	private static function secure_invite_url( string $path, string $raw_token ): string {
		if ( ! Security_Hardening::request_is_https() || ! self::is_base64url_secret( $raw_token, self::TOKEN_BYTES ) ) {
			throw new RuntimeException( 'secure-invite-origin-required' );
		}
		self::require_privacy_policy_url();
		$url = home_url( $path );
		self::assert_secure_same_origin_url( $url );
		return $url . '#t=' . rawurlencode( $raw_token );
	}

	/**
	 * Return only an HTTPS, canonical-origin endpoint for the standalone form.
	 *
	 * @param string $route Allowlisted REST route.
	 * @return string Canonical REST endpoint.
	 * @throws RuntimeException When the route is not public.
	 */
	public static function public_rest_url( string $route ): string {
		$allowed = array(
			'clm/v1/public/session',
			'clm/v1/public/session/extend',
			'clm/v1/public/emergency',
			'clm/v1/public/emergency/deletion-request',
			'clm/v1/public/talk-confirmation',
		);
		if ( ! in_array( $route, $allowed, true ) ) {
			throw new RuntimeException( 'public-endpoint-not-allowed' );
		}
		$url = rest_url( $route );
		self::assert_secure_same_origin_url( $url );
		return $url;
	}

	/**
	 * Return the published site privacy-policy URL only on the canonical origin.
	 *
	 * An empty string means WordPress has no published policy configured. An
	 * invalid cross-origin or non-HTTPS policy fails closed so an administrator
	 * cannot turn a trusted invitation page into an external redirect surface.
	 *
	 * @return string Canonical privacy-policy URL, or an empty string.
	 * @throws RuntimeException When a configured policy URL is unsafe.
	 */
	public static function privacy_policy_url(): string {
		$url = trim( (string) get_privacy_policy_url() );
		if ( '' === $url ) {
			return '';
		}
		self::assert_secure_same_origin_url( $url );
		return $url;
	}

	/**
	 * Require a public, unpassworded policy before an invitation workflow runs.
	 *
	 * @return string Canonical privacy-policy URL.
	 * @throws RuntimeException When no public policy is published or it is unsafe.
	 */
	public static function require_privacy_policy_url(): string {
		$url     = self::privacy_policy_url();
		$page_id = (int) get_option( 'wp_page_for_privacy_policy', 0 );
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		if (
			'' === $url
			|| ! $page instanceof \WP_Post
			|| 'publish' !== $page->post_status
			|| '' !== (string) $page->post_password
		) {
			throw new RuntimeException( 'privacy-policy-required' );
		}
		return $url;
	}

	/**
	 * Require an HTTPS URL on the canonical WordPress origin.
	 *
	 * @param string $url URL to validate.
	 * @throws RuntimeException When the current request is not HTTPS.
	 * @throws RuntimeException When the URL is not canonical and same-origin.
	 */
	private static function assert_secure_same_origin_url( string $url ): void {
		if ( ! Security_Hardening::request_is_https() ) {
			throw new RuntimeException( 'https-required' );
		}
		$expected = wp_parse_url( home_url( '/' ) );
		$actual   = wp_parse_url( $url );
		$port     = static fn ( array $parts ): int => isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		if (
			! is_array( $expected )
			|| ! is_array( $actual )
			|| 'https' !== strtolower( (string) ( $expected['scheme'] ?? '' ) )
			|| 'https' !== strtolower( (string) ( $actual['scheme'] ?? '' ) )
			|| '' === (string) ( $expected['host'] ?? '' )
			|| 0 !== strcasecmp( (string) $expected['host'], (string) ( $actual['host'] ?? '' ) )
			|| $port( $expected ) !== $port( $actual )
			|| isset( $actual['user'] )
			|| isset( $actual['pass'] )
			|| isset( $actual['fragment'] )
		) {
			throw new RuntimeException( 'canonical-https-origin-required' );
		}
	}

	/**
	 * Create a token for an invite-issuing service.
	 *
	 * Only the returned hash belongs in the database. The raw value is shown
	 * once to the authorized issuer and then discarded.
	 *
	 * @return array{token:string,token_hash:string}
	 */
	public static function generate_invite_secret(): array {
		$token = self::base64url_encode( random_bytes( self::TOKEN_BYTES ) );
		return array(
			'token'      => $token,
			'token_hash' => self::hash_invite_token( $token ),
		);
	}

	/**
	 * Hash an invite token exactly as the public exchange endpoint does.
	 *
	 * @param string $raw_token Base64url invitation secret.
	 * @return string Purpose-separated token hash.
	 * @throws RuntimeException When the token is not exactly 32 bytes.
	 */
	public static function hash_invite_token( string $raw_token ): string {
		$decoded = self::base64url_decode( $raw_token );
		if ( false === $decoded || self::TOKEN_BYTES !== strlen( $decoded ) ) {
			throw new RuntimeException( 'Invite tokens must contain exactly 32 random bytes.' );
		}
		return self::credential_hash( 'invite', $raw_token );
	}

	/** Register the only intentionally logged-out REST endpoints in the plugin. */
	public function register_rest_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/public/session',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'exchange_session' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/public/session/extend',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'extend_session' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/public/emergency',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit_emergency' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/public/emergency/deletion-request',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit_deletion_request' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/public/talk-confirmation',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit_talk_confirmation' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/public/talk-media',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_talk_media' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Exchange a strong invite token for a short-lived form session.
	 *
	 * @param WP_REST_Request $request Public session-exchange request.
	 * @return WP_REST_Response|WP_Error Session response or generic error.
	 * @throws RuntimeException When the invitation is unavailable.
	 * @throws RuntimeException When expired sessions cannot be removed.
	 * @throws RuntimeException When the per-invitation session cap is reached.
	 * @throws RuntimeException When session transport-key derivation fails.
	 * @throws RuntimeException When the session row cannot be inserted.
	 * @throws RuntimeException When the session transaction cannot commit.
	 */
	public function exchange_session( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$preflight = $this->public_preflight( $request, self::MAX_SESSION_BODY );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}
		if ( 2 !== count( $preflight ) || ! array_key_exists( 'purpose', $preflight ) || ! array_key_exists( 'token', $preflight ) ) {
			return $this->invalid_request();
		}
		$data    = $preflight;
		$purpose = isset( $data['purpose'] ) && is_string( $data['purpose'] ) ? $data['purpose'] : '';
		$token   = isset( $data['token'] ) && is_string( $data['token'] ) ? $data['token'] : '';
		if ( ! in_array( $purpose, array( self::PURPOSE_EMERGENCY, self::PURPOSE_TALK ), true ) ) {
			return $this->invalid_request();
		}
		$decoded_token = self::base64url_decode( $token );
		if ( false === $decoded_token || self::TOKEN_BYTES !== strlen( $decoded_token ) ) {
			return $this->unavailable();
		}
		try {
			$token_hash = self::credential_hash( 'invite', $token );
		} catch ( Throwable $error ) {
			self::forget( $decoded_token );
			return $this->unavailable();
		}

		$failure_key = '';
		$reservation = null;
		try {
			$failure_key = self::source_failure_key( 'session_exchange' );
			$reservation = self::reserve_failure_budget( $failure_key, self::SESSION_EXCHANGE_FAILURE_LIMIT );
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'source_key_failed' );
		}
		if ( null === $reservation ) {
			self::forget( $decoded_token );
			$token = '';
			do_action( 'clm_public_forms_security_event', 'session_exchange_throttled', array( 'purpose' => $purpose ) );
			return $this->rate_limited();
		}
		if ( false === $reservation && ! $this->invite_hash_is_available_for_exchange( $purpose, $token_hash ) ) {
			self::forget( $decoded_token );
			$token = '';
			do_action( 'clm_public_forms_security_event', 'session_exchange_throttled', array( 'purpose' => $purpose ) );
			return $this->rate_limited();
		}

		global $wpdb;
		$transport_key = '';
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			self::forget( $decoded_token );
			$token = '';
			return $this->unavailable();
		}
		try {
			$invite = $this->lock_invite_by_hash( $purpose, $token_hash );
			if ( ! $invite || ! $this->invite_is_available( $invite ) ) {
				throw new RuntimeException( 'invite-unavailable' );
			}
			$this->lock_active_emergency_target( $purpose, $invite );
			$session_table = $this->table( 'public_sessions' );
			$now           = self::utc_database_time();
			$deleted       = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE invite_id = %s AND purpose = %s AND (expires_at <= %s OR consumed_at IS NOT NULL) ORDER BY expires_at,id LIMIT 100',
					$session_table,
					(string) $invite->id,
					$purpose,
					$now
				)
			);
			if ( false === $deleted ) {
				throw new RuntimeException( 'session-cleanup-failed' );
			}
			// A live session counts toward the cap only during its first
			// SESSION_TTL. Extending keeps it usable but never holds the cap
			// longer than 15 minutes, so a family is not locked out.
			$active_sessions = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE invite_id = %s AND purpose = %s AND consumed_at IS NULL AND expires_at > %s AND created_at > %s',
					$session_table,
					(string) $invite->id,
					$purpose,
					$now,
					self::session_cap_cutoff()
				)
			);
			if ( self::MAX_ACTIVE_SESSIONS_PER_INVITE <= $active_sessions ) {
				throw new RuntimeException( 'invite-session-cap-reached' );
			}

			$session_id    = wp_generate_uuid4();
			$session_token = self::base64url_encode( random_bytes( self::TOKEN_BYTES ) );
			$csrf_token    = self::base64url_encode( random_bytes( self::CSRF_BYTES ) );
			$salt          = random_bytes( 32 );
			$transport_key = hash_hkdf( 'sha256', $decoded_token, 32, self::TRANSPORT_INFO, $salt );
			if ( 32 !== strlen( $transport_key ) ) {
				throw new RuntimeException( 'transport-key-failed' );
			}
			$group_id              = null === $invite->group_id ? null : (int) $invite->group_id;
			$wrapped_transport_key = $this->crypto->encrypt(
				self::base64url_encode( $transport_key ),
				self::TRANSPORT_PURPOSE,
				$session_id,
				$group_id
			);
			$expires               = gmdate( 'Y-m-d H:i:s', time() + self::SESSION_TTL );
			$notice                = self::PURPOSE_EMERGENCY === $purpose ? $this->consent_notice() : null;
			$inserted              = $wpdb->insert(
				$this->table( 'public_sessions' ),
				array(
					'id'                      => $session_id,
					'session_hash'            => self::credential_hash( 'session', $session_token ),
					'csrf_hash'               => self::credential_hash( 'csrf', $csrf_token ),
					'purpose'                 => $purpose,
					'invite_id'               => (string) $invite->id,
					'target_id'               => (string) $invite->target_id,
					'group_id'                => $group_id,
					'transport_key_encrypted' => $wrapped_transport_key,
					'notice_version'          => $notice['version'] ?? null,
					'notice_hash'             => $notice['hash'] ?? null,
					'expires_at'              => $expires,
					'consumed_at'             => null,
					'created_at'              => $now,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'session-insert-failed' );
			}

			$target = $this->target_summary( $purpose, (string) $invite->target_id );
			$aad    = $this->transport_aad( $purpose, $session_id, (string) $invite->target_id, $group_id );
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'session-commit-failed' );
			}
			$this->opportunistic_session_cleanup();

			$response = new WP_REST_Response(
				array(
					'ok'            => true,
					'purpose'       => $purpose,
					'csrf'          => $csrf_token,
					'transportSalt' => self::base64url_encode( $salt ),
					'aad'           => $aad,
					'expiresAt'     => self::database_time_to_iso( $expires ),
					'expiresIn'     => self::SESSION_TTL,
					'target'        => $target,
					'consent'       => $notice,
					'media'         => self::PURPOSE_TALK === $purpose
						? Private_Media::public_configuration()
						: null,
				),
				200
			);
			$response->header( 'Set-Cookie', $this->session_cookie_header( $purpose, $session_token, self::SESSION_TTL ) );
			if ( is_string( $reservation ) ) {
				self::release_failure_reservation( $failure_key, $reservation, self::SESSION_EXCHANGE_FAILURE_LIMIT );
			}
			return $response;
		} catch ( Throwable $error ) {
			if ( false === $wpdb->query( 'ROLLBACK' ) ) {
				do_action( 'clm_public_forms_security_event', 'session_exchange_rollback_failed', array( 'purpose' => $purpose ) );
			}
			do_action( 'clm_public_forms_security_event', 'session_exchange_rejected', array( 'purpose' => $purpose ) );
			return $this->unavailable();
		} finally {
			self::forget( $decoded_token );
			self::forget( $transport_key );
			$token = '';
		}
	}

	/**
	 * Extend an active form session without rotating transport keys or consuming
	 * the submission attempt budget.
	 *
	 * Each session may be extended MAX_EXTENSIONS_PER_SESSION times. The cookie
	 * and CSRF pair is authenticated without a transaction or lock first, so a
	 * guessed, expired or consumed pair never opens a transaction. A call that
	 * would add less than MIN_EXTENSION_GAIN is answered with the session's
	 * current expiry and is not counted. Otherwise an authenticated session's
	 * extensions are counted, and its rejected calls share a rolling failure
	 * budget, before START TRANSACTION.
	 *
	 * @param WP_REST_Request $request Public session-extension request.
	 * @return WP_REST_Response|WP_Error Updated expiry metadata or generic error.
	 * @throws RuntimeException When the bound session is unavailable.
	 * @throws RuntimeException When the bound invitation is unavailable.
	 * @throws RuntimeException When invitation and session scopes diverge.
	 * @throws RuntimeException When the session has reached its time or invitation ceiling.
	 * @throws RuntimeException When the session expiry cannot be updated.
	 * @throws RuntimeException When the extension transaction cannot commit.
	 */
	public function extend_session( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$preflight = $this->public_preflight( $request, self::MAX_SESSION_BODY );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}
		if ( 1 !== count( $preflight ) || ! array_key_exists( 'purpose', $preflight ) ) {
			return $this->invalid_request();
		}
		$purpose = is_string( $preflight['purpose'] ) ? $preflight['purpose'] : '';
		if ( ! in_array( $purpose, array( self::PURPOSE_EMERGENCY, self::PURPOSE_TALK ), true ) ) {
			return $this->invalid_request();
		}

		$cookie_name   = $this->session_cookie_name( $purpose );
		$session_token = isset( $_COOKIE[ $cookie_name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) ) : '';
		if ( ! self::is_base64url_secret( $session_token, self::TOKEN_BYTES ) ) {
			do_action( 'clm_public_forms_security_event', 'session_extend_rejected', array( 'purpose' => $purpose ) );
			return $this->unavailable();
		}

		// Nonlocking authentication outside any transaction. It never authorizes
		// the write: the transaction below repeats every check under its locks.
		// Budgets are keyed by the stored session hash only after this succeeds,
		// so made-up cookies cannot create abuse-control buckets.
		try {
			$session_hint = $this->read_public_session( $request, $purpose );
		} catch ( Throwable ) {
			$session_hint = null;
		}
		if ( ! $session_hint ) {
			do_action( 'clm_public_forms_security_event', 'session_extend_rejected', array( 'purpose' => $purpose ) );
			return $this->unavailable();
		}

		// A repeat straight after an extension, or a retry whose first reply was
		// lost, would add almost nothing: it reports the session as it stands,
		// without a budget slot, an extension or a transaction.
		$unextended = $this->unextended_session_response( $purpose, $session_hint, $session_token );
		if ( null !== $unextended ) {
			return $unextended;
		}

		try {
			$failure_key   = self::session_budget_key( 'session_extend_failures', (string) $session_hint->session_hash );
			$extension_key = self::session_budget_key( 'session_extensions', (string) $session_hint->session_hash );
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'session_key_failed' );
			do_action( 'clm_public_forms_security_event', 'session_extend_throttled', array( 'purpose' => $purpose ) );
			return $this->rate_limited();
		}
		// Like an invite exchange, every call holds a failure-budget slot and only
		// a successful extension gives it back.
		$failure_reservation = self::reserve_failure_budget( $failure_key, self::SESSION_EXTEND_FAILURE_LIMIT );
		if ( ! is_string( $failure_reservation ) ) {
			do_action( 'clm_public_forms_security_event', 'session_extend_throttled', array( 'purpose' => $purpose ) );
			return $this->rate_limited();
		}
		// Count the extension before any transaction; once the allowance is used
		// up the call is refused here without locking a row.
		$extension = self::reserve_session_extension( $extension_key );
		if ( null === $extension ) {
			do_action( 'clm_public_forms_security_event', 'session_extend_throttled', array( 'purpose' => $purpose ) );
			return $this->rate_limited();
		}
		if ( false === $extension ) {
			do_action( 'clm_public_forms_security_event', 'session_extend_rejected', array( 'purpose' => $purpose ) );
			return $this->unavailable();
		}

		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			self::release_session_extension( $extension_key, $extension['reservation'] );
			return $this->unavailable();
		}
		try {
			if ( self::PURPOSE_TALK === $purpose && ! Public_Talks::speaker_invites_enabled() ) {
				throw new RuntimeException( 'talk-unavailable' );
			}
			$invite = $this->lock_invite_by_id( $purpose, (string) $session_hint->invite_id );
			if ( ! $invite || ! $this->invite_is_available( $invite ) ) {
				throw new RuntimeException( 'invite-unavailable' );
			}
			$this->lock_active_emergency_target( $purpose, $invite );
			$session = $this->lock_public_session( $request, $purpose );
			if ( ! $session || ! self::session_matches_hint( $session, $session_hint ) ) {
				throw new RuntimeException( 'session-unavailable' );
			}
			if ( (string) $invite->target_id !== (string) $session->target_id || self::nullable_int( $invite->group_id ) !== self::nullable_int( $session->group_id ) ) {
				throw new RuntimeException( 'scope-mismatch' );
			}

			$utc                = new DateTimeZone( 'UTC' );
			$now_ts             = time();
			$now                = gmdate( 'Y-m-d H:i:s', $now_ts );
			$created_ts         = ( new DateTimeImmutable( (string) $session->created_at, $utc ) )->getTimestamp();
			$current_expires_ts = ( new DateTimeImmutable( (string) $session->expires_at, $utc ) )->getTimestamp();
			$invite_expires_ts  = ( new DateTimeImmutable( (string) $invite->expires_at, $utc ) )->getTimestamp();
			$max_session_ts     = $created_ts + self::MAX_SESSION_LIFETIME;
			$ceiling_ts         = min( $max_session_ts, $invite_expires_ts );
			if ( $current_expires_ts >= $ceiling_ts ) {
				throw new RuntimeException( 'session-extension-cap-reached' );
			}

			$new_expires_ts = min( max( $now_ts + self::SESSION_TTL, $current_expires_ts ), $ceiling_ts );
			$new_expires    = gmdate( 'Y-m-d H:i:s', $new_expires_ts );
			$expires_in     = max( 1, $new_expires_ts - $now_ts );
			// The counted allowance, limited further when the time or invitation
			// ceiling leaves room for fewer extensions.
			$extensions_remaining = min(
				max( 0, self::MAX_EXTENSIONS_PER_SESSION - (int) $extension['active'] ),
				(int) ceil( max( 0, $ceiling_ts - $new_expires_ts ) / self::SESSION_TTL )
			);

			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET expires_at = %s, last_seen_at = %s WHERE id = %s AND consumed_at IS NULL AND expires_at > %s',
					$this->table( 'public_sessions' ),
					$new_expires,
					$now,
					(string) $session->id,
					$now
				)
			);
			if ( false === $updated ) {
				throw new RuntimeException( 'session-extend-failed' );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'session-extend-commit-failed' );
			}
		} catch ( Throwable $error ) {
			if ( false === $wpdb->query( 'ROLLBACK' ) ) {
				do_action( 'clm_public_forms_security_event', 'session_extend_rollback_failed', array( 'purpose' => $purpose ) );
			}
			// A refused call did not extend anything, so it gives its extension
			// back; it keeps its failure-budget slot instead.
			self::release_session_extension( $extension_key, $extension['reservation'] );
			do_action( 'clm_public_forms_security_event', 'session_extend_rejected', array( 'purpose' => $purpose ) );
			return $this->unavailable();
		}

		self::release_failure_reservation( $failure_key, $failure_reservation, self::SESSION_EXTEND_FAILURE_LIMIT );
		return $this->session_extension_response( $purpose, $session_token, $new_expires, $expires_in, $extensions_remaining );
	}

	/**
	 * Answer an extension that would add less than MIN_EXTENSION_GAIN.
	 *
	 * Such a call extends nothing, so it uses no extension and no failure-budget
	 * slot and opens no transaction: it only reads. It reports the session's
	 * current expiry and the counted allowance left, and renews the cookie in
	 * case an earlier reply that set it was lost. It returns null when the call
	 * would add enough time, or when this read cannot confirm the invitation or
	 * the count, so the call takes the counted path, which checks everything
	 * again under its locks and budgets.
	 *
	 * @param string $purpose       Bound public-form purpose.
	 * @param object $session_hint  Nonlocking authenticated session.
	 * @param string $session_token Session cookie value.
	 * @return WP_REST_Response|null Current expiry metadata, or null to extend.
	 */
	private function unextended_session_response( string $purpose, object $session_hint, string $session_token ): ?WP_REST_Response {
		try {
			$utc        = new DateTimeZone( 'UTC' );
			$now_ts     = time();
			$expires_ts = ( new DateTimeImmutable( (string) $session_hint->expires_at, $utc ) )->getTimestamp();
			if ( $now_ts + self::SESSION_TTL - $expires_ts >= self::MIN_EXTENSION_GAIN ) {
				return null;
			}
			if ( self::PURPOSE_TALK === $purpose && ! Public_Talks::speaker_invites_enabled() ) {
				return null;
			}
			$invite = $this->read_invite_by_id( $purpose, (string) $session_hint->invite_id );
			if ( ! $invite
				|| ! $this->invite_is_available( $invite )
				|| (string) $invite->target_id !== (string) $session_hint->target_id
				|| self::nullable_int( $invite->group_id ) !== self::nullable_int( $session_hint->group_id ) ) {
				return null;
			}
			$created_ts        = ( new DateTimeImmutable( (string) $session_hint->created_at, $utc ) )->getTimestamp();
			$invite_expires_ts = ( new DateTimeImmutable( (string) $invite->expires_at, $utc ) )->getTimestamp();
			$ceiling_ts        = min( $created_ts + self::MAX_SESSION_LIFETIME, $invite_expires_ts );
			$used              = Abuse_Control_Store::active_count(
				'public_forms',
				self::session_budget_key( 'session_extensions', (string) $session_hint->session_hash ),
				self::MAX_EXTENSIONS_PER_SESSION,
				self::MAX_SESSION_LIFETIME,
				self::ABUSE_CONTROL_CLOCK_SKEW
			);
		} catch ( Throwable ) {
			return null;
		}

		return $this->session_extension_response(
			$purpose,
			$session_token,
			gmdate( 'Y-m-d H:i:s', $expires_ts ),
			max( 1, $expires_ts - $now_ts ),
			min(
				max( 0, self::MAX_EXTENSIONS_PER_SESSION - $used ),
				(int) ceil( max( 0, $ceiling_ts - $expires_ts ) / self::SESSION_TTL )
			)
		);
	}

	/**
	 * Build the session-extension reply and renew the session cookie.
	 *
	 * @param string $purpose              Bound public-form purpose.
	 * @param string $session_token        Session cookie value.
	 * @param string $expires_at           UTC database expiry timestamp.
	 * @param int    $expires_in           Seconds until the session expires.
	 * @param int    $extensions_remaining Counted extensions left.
	 * @return WP_REST_Response Expiry metadata.
	 */
	private function session_extension_response( string $purpose, string $session_token, string $expires_at, int $expires_in, int $extensions_remaining ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'ok'                  => true,
				'expiresAt'           => self::database_time_to_iso( $expires_at ),
				'expiresIn'           => $expires_in,
				'extensionsRemaining' => $extensions_remaining,
			),
			200
		);
		$response->header( 'Set-Cookie', $this->session_cookie_header( $purpose, $session_token, $expires_in ) );
		return $response;
	}

	/**
	 * Store a validated emergency record encrypted at rest.
	 *
	 * @param WP_REST_Request $request Encrypted emergency-form request.
	 * @return WP_REST_Response|WP_Error Submission response or generic error.
	 */
	public function submit_emergency( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$family_id = '';
		$response  = $this->consume_submission(
			$request,
			self::PURPOSE_EMERGENCY,
			self::MAX_EMERGENCY_BODY,
			function ( array $payload, object $session ) use ( &$family_id ): array {
				$normalized = $this->normalize_emergency_payload( $payload );
				$result     = $this->persist_emergency_record( $normalized, $session );
				$family_id  = (string) $session->target_id;
				return $result;
			},
			'clm_public_emergency_record_saved'
		);
		if ( $response instanceof WP_REST_Response ) {
			// Here, and not where the record is written: this form's own transaction has to be committed first.
			Emergency_Info_Request::note_family_answer( $family_id );
		}
		return $response;
	}

	/**
	 * Store a validated, encrypted deletion request.
	 *
	 * @param WP_REST_Request $request Encrypted deletion request.
	 * @return WP_REST_Response|WP_Error Submission response or generic error.
	 */
	public function submit_deletion_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->consume_submission(
			$request,
			self::PURPOSE_EMERGENCY,
			self::MAX_EMERGENCY_BODY,
			function ( array $payload, object $session ): array {
				$normalized = $this->normalize_deletion_payload( $payload );
				return $this->persist_deletion_request( $normalized, $session );
			},
			'clm_public_emergency_deletion_requested'
		);
	}

	/**
	 * Store a visiting-speaker confirmation directly on its bound talk.
	 *
	 * @param WP_REST_Request $request Encrypted talk-confirmation request.
	 * @return WP_REST_Response|WP_Error Submission response or generic error.
	 */
	public function submit_talk_confirmation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->consume_submission(
			$request,
			self::PURPOSE_TALK,
			self::MAX_TALK_BODY,
			function ( array $payload, object $session ): array {
				$normalized = $this->normalize_talk_payload( $payload );
				return $this->persist_talk_confirmation( $normalized, $session );
			},
			'clm_public_talk_confirmation_saved'
		);
	}

	/**
	 * Stage one encrypted talk-media file without consuming the invite.
	 *
	 * The session and invite rows are locked for the full operation. An exact
	 * replay from the same session is idempotent; a different pending upload
	 * replaces the earlier pending file. Confirmation separately activates it.
	 *
	 * @param WP_REST_Request $request Encrypted private-media request.
	 * @return WP_REST_Response|WP_Error Upload response or generic error.
	 */
	public function upload_talk_media( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$configuration = Private_Media::public_configuration();
		if ( true !== ( $configuration['enabled'] ?? false ) ) {
			return $this->unavailable();
		}
		$preflight = $this->public_preflight( $request, self::MAX_MEDIA_BODY );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}
		if ( 1 !== count( $preflight ) || ! array_key_exists( 'envelope', $preflight ) || ! is_array( $preflight['envelope'] ) ) {
			return $this->invalid_request();
		}
		if ( ! $this->consume_session_attempt( $request, self::PURPOSE_TALK ) ) {
			return $this->unavailable();
		}

		return $this->run_encrypted_transaction(
			$request,
			self::PURPOSE_TALK,
			$preflight['envelope'],
			self::MAX_MEDIA_TRANSPORT_PLAINTEXT,
			8,
			static function ( array $payload, object $invite, object $session ): array {
				unset( $invite );
				$result = Private_Media::store_pending(
					(string) $session->target_id,
					self::nullable_int( $session->group_id ),
					(string) $session->id,
					(string) $session->invite_id,
					$payload
				);
				self::require_audit(
					$result['replayed'] ? 'private_media.upload_replayed' : 'private_media.uploaded',
					'private_media',
					(string) $result['id'],
					self::nullable_int( $session->group_id ),
					array( 'bytes' => (int) $result['byteSize'] )
				);
				return $result;
			},
			static function ( array $result ): WP_REST_Response {
				return new WP_REST_Response(
					array(
						'ok'       => true,
						'mediaId'  => $result['id'],
						'byteSize' => $result['byteSize'],
					),
					$result['replayed'] ? 200 : 201
				);
			},
			'talk_media_rollback_failed',
			'talk_media_rejected',
			'public_form_media'
		);
	}

	/**
	 * Validate session/cookie/CSRF, decrypt transport, persist, and consume the
	 * invite in one transaction.
	 *
	 * @param WP_REST_Request $request   Encrypted public-form request.
	 * @param string          $purpose   Bound public-form purpose.
	 * @param int             $max_bytes Maximum accepted request bytes.
	 * @param callable        $persist   Validated persistence callback.
	 * @param string          $action    Fixed post-commit compatibility hook.
	 * @phpstan-param callable(array<string,mixed>,object):array<string,mixed> $persist
	 * @return WP_REST_Response|WP_Error Submission response or generic error.
	 */
	private function consume_submission( WP_REST_Request $request, string $purpose, int $max_bytes, callable $persist, string $action ): WP_REST_Response|WP_Error {
		$preflight = $this->public_preflight( $request, $max_bytes );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}
		if ( 1 !== count( $preflight ) || ! array_key_exists( 'envelope', $preflight ) ) {
			return $this->invalid_request();
		}
		if ( ! $this->consume_session_attempt( $request, $purpose ) ) {
			return $this->unavailable();
		}
		$envelope = $preflight['envelope'] ?? null;
		if ( ! is_array( $envelope ) ) {
			return $this->invalid_request();
		}

		return $this->run_encrypted_transaction(
			$request,
			$purpose,
			$envelope,
			self::MAX_TRANSPORT_PLAINTEXT,
			12,
			function ( array $payload, object $invite, object $session ) use ( $purpose, $persist, $action ): array {
				$result = $persist( $payload, $session );
				$this->consume_invite_and_session( $purpose, $invite, $session );
				self::require_submission_audit(
					$action,
					(string) $session->target_id,
					self::nullable_int( $session->group_id )
				);
				return $result;
			},
			function ( array $result, object $session ) use ( $purpose, $action ): WP_REST_Response {
				$response = new WP_REST_Response( array( 'ok' => true ), 201 );
				$response->header( 'Set-Cookie', $this->session_cookie_header( $purpose, '', 0 ) );
				try {
					do_action( $action, $result, (string) $session->target_id, self::nullable_int( $session->group_id ) );
				} catch ( Throwable $listener_error ) {
					// The submission is already committed. A faulty observer must never
					// turn a successful one-time submission into a false client failure.
					do_action( 'clm_public_forms_security_event', 'post_commit_listener_failed', array( 'purpose' => $purpose ) );
				}
				return $response;
			},
			'submission_rollback_failed',
			'submission_rejected',
			'public_form_submission',
			true
		);
	}

	/**
	 * Lock the bound invite and session, decrypt the transport envelope, run
	 * the persistence callback inside one transaction, and build the response.
	 *
	 * @param WP_REST_Request     $request                 Encrypted public-form request.
	 * @param string              $purpose                 Bound public-form purpose.
	 * @param array<string,mixed> $envelope                Transport envelope from preflight.
	 * @param int                 $max_plaintext           Maximum accepted plaintext bytes.
	 * @param int                 $json_depth              Maximum JSON decoding depth.
	 * @param callable            $persist                 In-transaction persistence callback.
	 * @param callable            $respond                 Post-commit response builder callback.
	 * @param string              $rollback_failed_event   Security audit event when ROLLBACK fails.
	 * @param string              $rejected_event          Security audit event when the request is rejected.
	 * @param string              $error_stage             Internal error log stage for unexpected errors.
	 * @param bool                $allow_validation_errors Whether Public_Form_Validation_Error returns a structured validation response.
	 * @phpstan-param int<1, max>                                                    $json_depth
	 * @phpstan-param callable(array<string,mixed>,object,object):array<string,mixed> $persist
	 * @phpstan-param callable(array<string,mixed>,object):WP_REST_Response           $respond
	 * @return WP_REST_Response|WP_Error Transaction response or generic error.
	 * @throws RuntimeException When the bound session is unavailable.
	 * @throws RuntimeException When the bound invitation is unavailable.
	 * @throws RuntimeException When invitation and session scopes diverge.
	 * @throws RuntimeException When the session transport key is invalid.
	 * @throws RuntimeException When the decrypted payload is not an object.
	 * @throws RuntimeException When the audited transaction cannot commit.
	 */
	private function run_encrypted_transaction(
		WP_REST_Request $request,
		string $purpose,
		array $envelope,
		int $max_plaintext,
		int $json_depth,
		callable $persist,
		callable $respond,
		string $rollback_failed_event,
		string $rejected_event,
		string $error_stage,
		bool $allow_validation_errors = false
	): WP_REST_Response|WP_Error {
		global $wpdb;
		$transport_key = '';
		$plaintext     = '';
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return $this->unavailable();
		}
		try {
			$session_hint = $this->read_public_session( $request, $purpose );
			if ( ! $session_hint ) {
				throw new RuntimeException( 'session-unavailable' );
			}
			$invite = $this->lock_invite_by_id( $purpose, (string) $session_hint->invite_id );
			if ( ! $invite || ! $this->invite_is_available( $invite ) ) {
				throw new RuntimeException( 'invite-unavailable' );
			}
			$this->lock_active_emergency_target( $purpose, $invite );
			$session = $this->lock_public_session( $request, $purpose );
			if ( ! $session || ! self::session_matches_hint( $session, $session_hint ) ) {
				throw new RuntimeException( 'session-unavailable' );
			}
			if ( (string) $invite->target_id !== (string) $session->target_id || self::nullable_int( $invite->group_id ) !== self::nullable_int( $session->group_id ) ) {
				throw new RuntimeException( 'scope-mismatch' );
			}

			$transport_key_encoded = $this->crypto->decrypt(
				(string) $session->transport_key_encrypted,
				self::TRANSPORT_PURPOSE,
				(string) $session->id,
				self::nullable_int( $session->group_id )
			);
			$transport_key         = self::base64url_decode( $transport_key_encoded );
			if ( false === $transport_key || 32 !== strlen( $transport_key ) ) {
				throw new RuntimeException( 'transport-key-invalid' );
			}
			$aad       = $this->transport_aad( $purpose, (string) $session->id, (string) $session->target_id, self::nullable_int( $session->group_id ) );
			$plaintext = $this->decrypt_transport(
				$envelope,
				$transport_key,
				$aad,
				$max_plaintext
			);
			$payload   = json_decode( $plaintext, true, $json_depth, JSON_THROW_ON_ERROR );
			if ( ! is_array( $payload ) || array_is_list( $payload ) ) {
				throw new RuntimeException( 'payload-invalid' );
			}

			$result = $persist( $payload, $invite, $session );
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'transaction-commit-failed' );
			}
			Private_Media::commit_filesystem_changes();

			return $respond( $result, $session );
		} catch ( Throwable $error ) {
			if ( false === $wpdb->query( 'ROLLBACK' ) ) {
				do_action( 'clm_public_forms_security_event', $rollback_failed_event, array( 'purpose' => $purpose ) );
			}
			if ( class_exists( Private_Media::class ) ) {
				Private_Media::rollback_filesystem_changes();
			}
			if ( $allow_validation_errors && $error instanceof Public_Form_Validation_Error ) {
				do_action( 'clm_public_forms_security_event', $rejected_event, array( 'purpose' => $purpose ) );
				return $this->validation_failed( $error );
			}
			if ( ! $error instanceof Domain\Domain_Error ) {
				do_action( 'clm_overseer_internal_error', $error_stage, Internal_Error_Log::source( $error ) );
			}
			do_action( 'clm_public_forms_security_event', $rejected_event, array( 'purpose' => $purpose ) );
			return $this->invalid_request();
		} finally {
			self::forget( $transport_key );
			self::forget( $plaintext );
		}
	}

	/**
	 * Validate request transport without retaining raw body or client address.
	 *
	 * @param WP_REST_Request $request   Public REST request.
	 * @param int             $max_bytes Maximum accepted request bytes.
	 * @return array<string,mixed>|WP_Error Decoded object or generic error.
	 */
	private function public_preflight( WP_REST_Request $request, int $max_bytes ): array|WP_Error {
		if ( ! Security_Hardening::request_is_https() ) {
			return new WP_Error( 'clm_https_required', __( 'This secure form is unavailable.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
		}
		if ( ! $this->is_same_origin( $request ) ) {
			return $this->unavailable();
		}
		try {
			self::require_privacy_policy_url();
		} catch ( Throwable ) {
			return new WP_Error( 'clm_privacy_policy_required', __( 'This secure form is unavailable.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
		}
		$content_type = strtolower( (string) $request->get_header( 'content-type' ) );
		if ( ! str_starts_with( $content_type, 'application/json' ) ) {
			return $this->invalid_request();
		}
		$declared_length = trim( (string) $request->get_header( 'content-length' ) );
		if ( '' !== $declared_length && ( ! ctype_digit( $declared_length ) || (int) $declared_length > $max_bytes ) ) {
			return new WP_Error( 'clm_invalid_request', __( 'The submitted information was invalid.', 'clm-overseer-suite' ), array( 'status' => 413 ) );
		}
		$body = $request->get_body();
		if ( '' === $body || strlen( $body ) > $max_bytes ) {
			return new WP_Error( 'clm_invalid_request', __( 'The submitted information was invalid.', 'clm-overseer-suite' ), array( 'status' => 413 ) );
		}
		try {
			$decoded = json_decode( $body, true, 12, JSON_THROW_ON_ERROR );
		} catch ( Throwable $error ) {
			return $this->invalid_request();
		}
		return is_array( $decoded ) && ! array_is_list( $decoded ) ? $decoded : $this->invalid_request();
	}

	/**
	 * Lock an invite selected by its hash.
	 *
	 * @param string $purpose    Bound public-form purpose.
	 * @param string $token_hash Purpose-separated invitation hash.
	 * @return object|null Normalized locked invitation.
	 */
	private function lock_invite_by_hash( string $purpose, string $token_hash ): ?object {
		global $wpdb;
		$table = $this->invite_table( $purpose );
		$row   = self::PURPOSE_EMERGENCY === $purpose
			? $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, family_id AS target_id, group_id, expires_at, disabled, max_uses, use_count FROM %i WHERE token_hash = %s LIMIT 1 FOR UPDATE',
					$table,
					$token_hash
				)
			)
			: $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, talk_id AS target_id, NULL AS group_id, expires_at, disabled, max_uses, use_count FROM %i WHERE token_hash = %s LIMIT 1 FOR UPDATE',
					$table,
					$token_hash
				)
			);
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Check whether a proven invite can bypass a saturated shared-source bucket.
	 *
	 * This check is deliberately nonlocking and read-only. It does not authorize
	 * an exchange; the normal transaction repeats every authoritative check under
	 * the established locks. Its only purpose is to keep a valid invite usable
	 * behind shared NAT while preventing random or exhausted credentials from
	 * reaching START TRANSACTION.
	 *
	 * @param string $purpose    Bound public-form purpose.
	 * @param string $token_hash Purpose-separated invitation hash.
	 * @return bool Whether the invite can plausibly complete an exchange.
	 */
	private function invite_hash_is_available_for_exchange( string $purpose, string $token_hash ): bool {
		if ( ! in_array( $purpose, array( self::PURPOSE_EMERGENCY, self::PURPOSE_TALK ), true ) ) {
			return false;
		}

		global $wpdb;
		try {
			Db::clear_error();
			$invite = self::PURPOSE_EMERGENCY === $purpose
				? $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, family_id AS target_id, group_id, expires_at, disabled, max_uses, use_count FROM %i WHERE token_hash = %s LIMIT 1',
						$this->invite_table( $purpose ),
						$token_hash
					)
				)
				: $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, talk_id AS target_id, NULL AS group_id, expires_at, disabled, max_uses, use_count FROM %i WHERE token_hash = %s LIMIT 1',
						$this->invite_table( $purpose ),
						$token_hash
					)
				);
			if ( Db::has_error() || ! is_object( $invite ) || ! $this->invite_is_available( $invite ) ) {
				return false;
			}

			Db::clear_error();
			// Mirror the exchange's cap: only sessions in their first SESSION_TTL count.
			$active_session_count = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE invite_id = %s AND purpose = %s AND consumed_at IS NULL AND expires_at > %s AND created_at > %s',
					$this->table( 'public_sessions' ),
					(string) $invite->id,
					$purpose,
					self::utc_database_time(),
					self::session_cap_cutoff()
				)
			);
			if (
				Db::has_error()
				|| ( ! is_int( $active_session_count ) && ! is_string( $active_session_count ) )
				|| 1 !== preg_match( '/\A[0-9]{1,10}\z/', (string) $active_session_count )
				|| self::MAX_ACTIVE_SESSIONS_PER_INVITE <= (int) $active_session_count
			) {
				return false;
			}

			if ( self::PURPOSE_EMERGENCY === $purpose ) {
				$group_id = self::nullable_int( $invite->group_id ?? null );
				if ( null === $group_id || $group_id <= 0 ) {
					return false;
				}
				Db::clear_error();
				$target = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT f.id FROM %i f INNER JOIN %i g ON g.id = f.group_id WHERE f.id = %s AND f.group_id = %d AND g.active = 1 AND g.deleted_at IS NULL LIMIT 1',
						$this->table( 'emergency_families' ),
						$this->table( 'groups' ),
						(string) $invite->target_id,
						$group_id
					)
				);
				return ! Db::has_error() && is_string( $target ) && '' !== $target;
			}

			Db::clear_error();
			$talk = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT date, status FROM %i WHERE id = %s LIMIT 1',
					$this->table( 'public_talks' ),
					(string) $invite->target_id
				),
				ARRAY_A
			);
			return ! Db::has_error() && is_array( $talk ) && self::talk_is_publicly_available( $talk );
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'availability_check_failed' );
			return false;
		}
	}

	/**
	 * Lock an invite by internal ID and return the same normalized shape.
	 *
	 * @param string $purpose   Bound public-form purpose.
	 * @param string $invite_id Invitation identifier.
	 * @return object|null Normalized locked invitation.
	 */
	private function lock_invite_by_id( string $purpose, string $invite_id ): ?object {
		return $this->invite_by_id( $purpose, $invite_id, true );
	}

	/**
	 * Read an invite by internal ID without locking it, for reporting only.
	 *
	 * @param string $purpose   Bound public-form purpose.
	 * @param string $invite_id Invitation identifier.
	 * @return object|null Normalized invitation.
	 */
	private function read_invite_by_id( string $purpose, string $invite_id ): ?object {
		return $this->invite_by_id( $purpose, $invite_id, false );
	}

	/**
	 * Load an invite by internal ID and optionally lock its row.
	 *
	 * @param string $purpose   Bound public-form purpose.
	 * @param string $invite_id Invitation identifier.
	 * @param bool   $lock      Whether to acquire a row lock.
	 * @return object|null Normalized invitation.
	 */
	private function invite_by_id( string $purpose, string $invite_id, bool $lock ): ?object {
		global $wpdb;
		$table = $this->invite_table( $purpose );
		if ( self::PURPOSE_EMERGENCY === $purpose ) {
			$row = $lock
				? $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, family_id AS target_id, group_id, expires_at, disabled, max_uses, use_count FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
						$table,
						$invite_id
					)
				)
				: $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, family_id AS target_id, group_id, expires_at, disabled, max_uses, use_count FROM %i WHERE id = %s LIMIT 1',
						$table,
						$invite_id
					)
				);
		} else {
			$row = $lock
				? $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, talk_id AS target_id, NULL AS group_id, expires_at, disabled, max_uses, use_count FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
						$table,
						$invite_id
					)
				)
				: $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, talk_id AS target_id, NULL AS group_id, expires_at, disabled, max_uses, use_count FROM %i WHERE id = %s LIMIT 1',
						$table,
						$invite_id
					)
				);
		}
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Require an emergency invitation's family and group to remain active.
	 *
	 * @param string $purpose Bound public-form purpose.
	 * @param object $invite  Locked normalized invitation.
	 * @throws RuntimeException When the invitation has no authoritative group.
	 * @throws RuntimeException When its family no longer matches that group.
	 * @throws RuntimeException When its authoritative group is inactive.
	 */
	private function lock_active_emergency_target( string $purpose, object $invite ): void {
		if ( self::PURPOSE_EMERGENCY !== $purpose ) {
			return;
		}
		global $wpdb;
		$group_id = self::nullable_int( $invite->group_id ?? null );
		if ( null === $group_id || $group_id <= 0 ) {
			throw new RuntimeException( 'emergency-scope-unavailable' );
		}
		$families = $this->table( 'emergency_families' );
		$groups   = $this->table( 'groups' );
		$family   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,group_id FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
				$families,
				(string) $invite->target_id
			)
		);
		if ( ! is_object( $family ) || (int) $family->group_id !== $group_id ) {
			throw new RuntimeException( 'emergency-family-unavailable' );
		}
		$active = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND active = 1 AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
				$groups,
				$group_id
			)
		);
		if ( null === $active ) {
			throw new RuntimeException( 'emergency-group-unavailable' );
		}
	}

	/**
	 * Check locked invite state. All failure modes intentionally look alike.
	 *
	 * @param object $invite Locked normalized invitation.
	 * @return bool Whether the invitation can be used now.
	 */
	private function invite_is_available( object $invite ): bool {
		if ( 0 !== (int) $invite->disabled ) {
			return false;
		}
		$max_uses = (int) $invite->max_uses;
		if ( $max_uses < 1 || (int) $invite->use_count >= $max_uses ) {
			return false;
		}
		if ( ! is_string( $invite->expires_at ) || '' === $invite->expires_at ) {
			return false;
		}
		try {
			$expiry = new DateTimeImmutable( $invite->expires_at, new DateTimeZone( 'UTC' ) );
			return $expiry->getTimestamp() > time();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Lock and validate a short-lived session, cookie, and separate CSRF value.
	 *
	 * @param WP_REST_Request $request Public form request.
	 * @param string          $purpose Bound public-form purpose.
	 * @return object|null Locked valid session.
	 */
	private function lock_public_session( WP_REST_Request $request, string $purpose ): ?object {
		return $this->authenticated_public_session( $request, $purpose, true );
	}

	/**
	 * Authenticate a session without locking it so its invite can be locked first.
	 *
	 * The same session is authenticated and locked again after the invite and
	 * emergency target. This hint never authorizes a write by itself.
	 *
	 * @param WP_REST_Request $request Public form request.
	 * @param string          $purpose Bound public-form purpose.
	 * @return object|null Valid session hint.
	 */
	private function read_public_session( WP_REST_Request $request, string $purpose ): ?object {
		return $this->authenticated_public_session( $request, $purpose, false );
	}

	/**
	 * Authenticate a public session and optionally lock its row.
	 *
	 * @param WP_REST_Request $request Public form request.
	 * @param string          $purpose Bound public-form purpose.
	 * @param bool            $lock    Whether to acquire a row lock.
	 * @return object|null Valid session.
	 */
	private function authenticated_public_session( WP_REST_Request $request, string $purpose, bool $lock ): ?object {
		global $wpdb;
		$cookie_name = $this->session_cookie_name( $purpose );
		$cookie      = isset( $_COOKIE[ $cookie_name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) ) : '';
		$csrf        = (string) $request->get_header( 'x-clm-csrf' );
		if ( ! self::is_base64url_secret( $cookie, self::TOKEN_BYTES ) || ! self::is_base64url_secret( $csrf, self::CSRF_BYTES ) ) {
			return null;
		}
		$session_hash = self::credential_hash( 'session', $cookie );
		$row          = $lock
			? $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, session_hash, csrf_hash, purpose, invite_id, target_id, group_id, transport_key_encrypted, notice_version, notice_hash, created_at, expires_at, consumed_at FROM %i WHERE session_hash = %s LIMIT 1 FOR UPDATE',
					$this->table( 'public_sessions' ),
					$session_hash
				)
			)
			: $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, session_hash, csrf_hash, purpose, invite_id, target_id, group_id, transport_key_encrypted, notice_version, notice_hash, created_at, expires_at, consumed_at FROM %i WHERE session_hash = %s LIMIT 1',
					$this->table( 'public_sessions' ),
					$session_hash
				)
			);
		if ( ! is_object( $row ) || $purpose !== (string) $row->purpose || null !== $row->consumed_at ) {
			return null;
		}
		if ( ! hash_equals( (string) $row->csrf_hash, self::credential_hash( 'csrf', $csrf ) ) ) {
			return null;
		}
		try {
			$expires = new DateTimeImmutable( (string) $row->expires_at, new DateTimeZone( 'UTC' ) );
			return $expires->getTimestamp() > time() ? $row : null;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Confirm the locked session still has the scope authenticated by the hint.
	 *
	 * @param object $session Locked and authenticated session.
	 * @param object $hint    Earlier non-locking authenticated session hint.
	 * @return bool Whether the immutable scope fields still match.
	 */
	private static function session_matches_hint( object $session, object $hint ): bool {
		return (string) $session->id === (string) $hint->id
			&& (string) $session->purpose === (string) $hint->purpose
			&& (string) $session->invite_id === (string) $hint->invite_id
			&& (string) $session->target_id === (string) $hint->target_id
			&& self::nullable_int( $session->group_id ) === self::nullable_int( $hint->group_id );
	}

	/**
	 * Atomically count work against an authenticated invite session.
	 *
	 * This deliberately avoids IP-wide counters: several invitees may share a
	 * congregation proxy, and one client must not be able to deny all of them.
	 * The counter is committed before payload processing so malformed attempts
	 * cannot evade it by forcing the later data transaction to roll back.
	 *
	 * @param WP_REST_Request $request Public form request.
	 * @param string          $purpose Bound public-form purpose.
	 * @return bool Whether one attempt was durably counted.
	 * @throws RuntimeException When the session is unavailable.
	 * @throws RuntimeException When the counter transaction cannot commit.
	 */
	private function consume_session_attempt( WP_REST_Request $request, string $purpose ): bool {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}
		try {
			$session = $this->lock_public_session( $request, $purpose );
			if ( ! $session ) {
				throw new RuntimeException( 'session-unavailable' );
			}
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET attempts = attempts + 1, last_seen_at = %s WHERE id = %s AND consumed_at IS NULL AND attempts < %d',
					$this->table( 'public_sessions' ),
					self::utc_database_time(),
					(string) $session->id,
					self::MAX_ATTEMPTS_PER_SESSION
				)
			);
			if ( 1 !== $updated || false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'session-attempt-rejected' );
			}
			return true;
		} catch ( Throwable $error ) {
			if ( false === $wpdb->query( 'ROLLBACK' ) ) {
				do_action( 'clm_public_forms_security_event', 'session_attempt_rollback_failed', array( 'purpose' => $purpose ) );
			}
			return false;
		}
	}

	/**
	 * Atomically consume both the invite allowance and the form session.
	 *
	 * @param string $purpose Bound public-form purpose.
	 * @param object $invite  Locked normalized invitation.
	 * @param object $session Locked public session.
	 * @throws RuntimeException When the invitation cannot be consumed.
	 * @throws RuntimeException When the session cannot be consumed.
	 */
	private function consume_invite_and_session( string $purpose, object $invite, object $session ): void {
		global $wpdb;
		$now     = self::utc_database_time();
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET use_count = use_count + 1, last_used_at = %s, updated_at = %s WHERE id = %s AND disabled = 0 AND expires_at > %s AND use_count < max_uses',
				$this->invite_table( $purpose ),
				$now,
				$now,
				(string) $invite->id,
				$now
			)
		);
		if ( 1 !== $updated ) {
			throw new RuntimeException( 'invite-consume-failed' );
		}
		$consumed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET consumed_at = %s WHERE id = %s AND consumed_at IS NULL',
				$this->table( 'public_sessions' ),
				$now,
				(string) $session->id
			)
		);
		if ( 1 !== $consumed ) {
			throw new RuntimeException( 'session-consume-failed' );
		}
	}

	/**
	 * Return only the minimum target data needed to render a form.
	 *
	 * @param string $purpose   Bound public-form purpose.
	 * @param string $target_id Bound target identifier.
	 * @return array<string,mixed> Minimal public target summary.
	 * @throws RuntimeException When the bound talk does not exist.
	 * @throws RuntimeException When the talk cannot accept public submissions.
	 * @throws RuntimeException When encrypted speaker data is not an object.
	 */
	private function target_summary( string $purpose, string $target_id ): array {
		if ( self::PURPOSE_EMERGENCY === $purpose ) {
			return array(
				'kind'  => 'emergency',
				'label' => __( 'Your family', 'clm-overseer-suite' ),
			);
		}
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, date, talk_number, title, speaker_name, speaker_congregation, speaker_payload_encrypted, status FROM %i WHERE id = %s LIMIT 1',
				$this->table( 'public_talks' ),
				$target_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'talk-not-found' );
		}
		$date = self::single_line( $row['date'], 10, true );
		if ( ! self::talk_is_publicly_available( $row ) ) {
			throw new RuntimeException( 'talk-unavailable' );
		}
		$speaker = array(
			'speakerName'         => (string) $row['speaker_name'],
			'speakerCongregation' => (string) $row['speaker_congregation'],
		);
		if ( ! empty( $row['speaker_payload_encrypted'] ) ) {
			$decoded = json_decode(
				$this->crypto->decrypt( (string) $row['speaker_payload_encrypted'], 'talk.speaker', $target_id, null ),
				true,
				16,
				JSON_THROW_ON_ERROR
			);
			if ( ! is_array( $decoded ) ) {
				throw new RuntimeException( 'talk-speaker-invalid' );
			}
			$speaker = $decoded;
		}
		return array(
			'kind'                => 'talk',
			'date'                => $date,
			'talkNumber'          => null === $row['talk_number'] ? null : (int) $row['talk_number'],
			'title'               => self::single_line( $row['title'], 200, false ),
			'speakerName'         => self::single_line( $speaker['speakerName'] ?? '', 120, false ),
			'speakerCongregation' => self::single_line( $speaker['speakerCongregation'] ?? '', 120, false ),
			'status'              => self::single_line( $row['status'], 20, false ),
		);
	}

	/**
	 * Persist a family record whose scope comes only from session state.
	 *
	 * @param array<string,mixed> $payload Validated emergency payload.
	 * @param object              $session Locked public session.
	 * @return array<string,mixed> Persisted record identifier.
	 * @throws RuntimeException When the bound consent notice is invalid.
	 * @throws RuntimeException When the record cannot be encoded.
	 * @throws RuntimeException When the record cannot be written.
	 */
	private function persist_emergency_record( array $payload, object $session ): array {
		global $wpdb;
		$table     = $this->table( 'emergency_records' );
		$family_id = (string) $session->target_id;
		$group_id  = self::nullable_int( $session->group_id );
		$existing  = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id,source,deleted_at FROM %i WHERE family_id = %s LIMIT 1 FOR UPDATE', $table, $family_id )
		);
		self::assert_public_record_replaceable( $existing );
		$record_id = is_object( $existing ) ? (string) $existing->id : wp_generate_uuid4();
		$notice    = array(
			'version' => self::single_line( $session->notice_version ?? '', 80, true ),
			'hash'    => self::single_line( $session->notice_hash ?? '', 64, true ),
		);
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $notice['hash'] ) ) {
			throw new RuntimeException( 'consent-notice-invalid' );
		}
		$now                          = self::utc_database_time();
		$payload['consentVersion']    = $notice['version'];
		$payload['consentNoticeHash'] = $notice['hash'];
		$payload['receivedAt']        = self::database_time_to_iso( $now );
		$encoded                      = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) ) {
			throw new RuntimeException( 'record-encoding-failed' );
		}
		$encrypted = $this->crypto->encrypt( $encoded, 'emergency_record', $record_id, $group_id );
		$values    = array(
			'family_id'         => $family_id,
			'group_id'          => $group_id,
			'encrypted_payload' => $encrypted,
			'source'            => 'public_form',
			'consent_version'   => $notice['version'],
			'consent_hash'      => $notice['hash'],
			'consented_at'      => $now,
			'submitted_at'      => $now,
			'deleted_at'        => null,
			'updated_at'        => $now,
		);
		if ( is_object( $existing ) ) {
			$ok = $wpdb->update( $table, $values, array( 'id' => $record_id ) );
		} else {
			$values = array_merge( array( 'id' => $record_id ), $values, array( 'created_at' => $now ) );
			$ok     = $wpdb->insert( $table, $values );
		}
		if ( false === $ok ) {
			throw new RuntimeException( 'record-write-failed' );
		}
		return array( 'record_id' => $record_id );
	}

	/**
	 * Prevent a reusable public invitation from replacing overseer-curated data.
	 *
	 * Emergency::link_form_may_replace() has the rule. A row that waits for
	 * deletion is not shown anywhere, so it counts as no record. The row is
	 * locked by the caller.
	 *
	 * @param mixed $existing Locked existing record, when present.
	 * @throws RuntimeException When an overseer-curated record already exists.
	 */
	private static function assert_public_record_replaceable( mixed $existing ): void {
		$shown = is_object( $existing ) && null === ( $existing->deleted_at ?? null );
		if ( $shown && ! Emergency::link_form_may_replace( (string) ( $existing->source ?? '' ) ) ) {
			throw new RuntimeException( 'record-managed-by-overseer' );
		}
	}

	/**
	 * Persist a deletion request without trusting a client target identifier.
	 *
	 * @param array<string,mixed> $payload Validated deletion payload.
	 * @param object              $session Locked public session.
	 * @return array<string,mixed> Persisted request identifier.
	 * @throws RuntimeException When the request cannot be encoded.
	 * @throws RuntimeException When the request cannot be written.
	 */
	private function persist_deletion_request( array $payload, object $session ): array {
		global $wpdb;
		$id                    = wp_generate_uuid4();
		$family_id             = (string) $session->target_id;
		$group_id              = self::nullable_int( $session->group_id );
		$now                   = self::utc_database_time();
		$payload['receivedAt'] = self::database_time_to_iso( $now );
		$encoded               = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) ) {
			throw new RuntimeException( 'deletion-encoding-failed' );
		}
		$encrypted = $this->crypto->encrypt( $encoded, 'emergency_deletion_request', $id, $group_id );
		$ok        = $wpdb->insert(
			$this->table( 'emergency_deletion_requests' ),
			array(
				'id'                => $id,
				'family_id'         => $family_id,
				'group_id'          => $group_id,
				'encrypted_payload' => $encrypted,
				'status'            => 'open',
				'requested_at'      => $now,
				'created_at'        => $now,
				'resolved_at'       => null,
			)
		);
		if ( false === $ok ) {
			throw new RuntimeException( 'deletion-write-failed' );
		}
		return array( 'request_id' => $id );
	}

	/**
	 * Persist a confirmation on the talk already bound to the invite.
	 *
	 * @param array<string,mixed> $payload Validated confirmation payload.
	 * @param object              $session Locked public session.
	 * @return array<string,mixed> Persisted public-talk identifier.
	 * @throws RuntimeException When the bound talk cannot accept a submission.
	 * @throws RuntimeException When the confirmation cannot be encoded.
	 * @throws RuntimeException When the confirmation cannot be written.
	 */
	private function persist_talk_confirmation( array $payload, object $session ): array {
		global $wpdb;
		$talk_id  = (string) $session->target_id;
		$group_id = self::nullable_int( $session->group_id );
		$talk     = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, date, status, row_version FROM %i WHERE id = %s LIMIT 1 FOR UPDATE',
				$this->table( 'public_talks' ),
				$talk_id
			),
			ARRAY_A
		);
		if ( ! is_array( $talk ) || ! self::talk_is_publicly_available( $talk ) ) {
			throw new RuntimeException( 'talk-unavailable' );
		}
		$current_version       = self::current_talk_row_version( $talk );
		$now                   = self::utc_database_time();
		$payload['receivedAt'] = self::database_time_to_iso( $now );
		$encoded               = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) ) {
			throw new RuntimeException( 'talk-encoding-failed' );
		}
		$encrypted = $this->crypto->encrypt( $encoded, 'talk_confirmation', $talk_id, $group_id );
		Private_Media::activate_for_confirmation(
			$talk_id,
			$group_id,
			(string) $session->id,
			(string) $session->invite_id,
			(bool) $payload['hasMedia']
		);
		$updated = $wpdb->update(
			$this->table( 'public_talks' ),
			array(
				'confirmation_encrypted'     => $encrypted,
				'confirmation_received_at'   => $now,
				'confirmed_at'               => null,
				'confirmation_review_status' => 'pending',
				'confirmation_reviewed_at'   => null,
				'confirmation_reviewed_by'   => null,
				'updated_at'                 => $now,
				'row_version'                => $current_version + 1,
			),
			array(
				'id'          => $talk_id,
				'status'      => (string) $talk['status'],
				'row_version' => $current_version,
			)
		);
		if ( false === $updated || 0 === $updated ) {
			throw new RuntimeException( 'talk-write-failed' );
		}
		return array( 'talk_id' => $talk_id );
	}

	/**
	 * Return the valid optimistic version held by one locked public-talk row.
	 *
	 * Public submission failures deliberately remain generic; the caller rolls
	 * back the invite, session, media, and talk transaction on this exception.
	 *
	 * @param array<string,mixed> $talk Locked public-talk row.
	 * @return int Current aggregate version.
	 * @throws RuntimeException When the stored version is absent, malformed, or exhausted.
	 */
	private static function current_talk_row_version( array $talk ): int {
		$raw = $talk['row_version'] ?? null;
		if ( ( ! is_int( $raw ) && ! is_string( $raw ) ) || 1 !== preg_match( '/\A[0-9]{1,10}\z/', (string) $raw ) ) {
			throw new RuntimeException( 'talk-version-exhausted' );
		}
		$version = (int) $raw;
		if ( $version < 1 || $version >= 4294967295 ) {
			throw new RuntimeException( 'talk-version-exhausted' );
		}
		return $version;
	}

	/**
	 * Strictly validate the current emergency form schema.
	 *
	 * @param array<string,mixed> $input Decrypted browser input.
	 * @return array<string,mixed> Normalized emergency payload.
	 * @throws RuntimeException When structural keys or types are invalid.
	 */
	private function normalize_emergency_payload( array $input ): array {
		self::assert_exact_keys(
			$input,
			array(
				'contactName',
				'contactPhone',
				'contactEmail',
				'currentAddress',
				'emergencyContactName',
				'emergencyContactRelationship',
				'emergencyContactPhone',
				'emergencyContactEmail',
				'emergencyAddress',
				'additionalNotes',
				'consentName',
				'consentAccepted',
			)
		);
		if ( ! is_bool( $input['consentAccepted'] ?? null ) ) {
			throw new RuntimeException( 'consent-invalid' );
		}

		$errors     = array();
		$normalized = array();
		$collect    = static function ( callable $validator ) use ( &$errors ): mixed {
			try {
				return $validator();
			} catch ( Public_Form_Validation_Error $error ) {
				foreach ( $error->fields() as $field_name => $message ) {
					if ( ! isset( $errors[ $field_name ] ) ) {
						$errors[ $field_name ] = $message;
					}
				}
				return null;
			}
		};

		$normalized['contactName']                  = $collect( static fn (): string => self::single_line( $input['contactName'] ?? null, 120, true, 'contactName' ) );
		$normalized['contactPhone']                 = $collect( static fn (): string => self::phone( $input['contactPhone'] ?? null, true, 'contactPhone' ) );
		$normalized['contactEmail']                 = $collect( static fn (): string => self::email( $input['contactEmail'] ?? null, 'contactEmail' ) );
		$normalized['currentAddress']               = $collect( static fn (): array => self::address( $input['currentAddress'] ?? null, 'currentAddress' ) );
		$normalized['emergencyContactName']         = $collect( static fn (): string => self::single_line( $input['emergencyContactName'] ?? null, 120, true, 'emergencyContactName' ) );
		$normalized['emergencyContactRelationship'] = $collect( static fn (): string => self::single_line( $input['emergencyContactRelationship'] ?? null, 80, false, 'emergencyContactRelationship' ) );
		$normalized['emergencyContactPhone']        = $collect( static fn (): string => self::phone( $input['emergencyContactPhone'] ?? null, true, 'emergencyContactPhone' ) );
		$normalized['emergencyContactEmail']        = $collect( static fn (): string => self::email( $input['emergencyContactEmail'] ?? null, 'emergencyContactEmail' ) );
		$normalized['emergencyAddress']             = $collect( static fn (): array => self::address( $input['emergencyAddress'] ?? null, 'emergencyAddress' ) );
		$normalized['additionalNotes']              = $collect( static fn (): string => self::multiline( $input['additionalNotes'] ?? null, 2000, 'additionalNotes' ) );
		$normalized['consentName']                  = $collect( static fn (): string => self::single_line( $input['consentName'] ?? null, 120, true, 'consentName' ) );
		if ( true !== $input['consentAccepted'] ) {
			$errors['consentAccepted'] = __( 'Please confirm your consent before submitting.', 'clm-overseer-suite' );
		}
		$normalized['consentAccepted'] = true;

		if ( array() !== $errors ) {
			self::throw_validation_errors( $errors );
		}
		return $normalized;
	}

	/**
	 * Strictly validate a deletion request.
	 *
	 * @param array<string,mixed> $input Decrypted browser input.
	 * @return array<string,mixed> Normalized deletion payload.
	 */
	private function normalize_deletion_payload( array $input ): array {
		self::assert_exact_keys( $input, array( 'requesterName', 'requesterContact', 'reason' ) );
		$errors  = array();
		$collect = static function ( callable $validator ) use ( &$errors ): mixed {
			try {
				return $validator();
			} catch ( Public_Form_Validation_Error $error ) {
				foreach ( $error->fields() as $field_name => $message ) {
					if ( ! isset( $errors[ $field_name ] ) ) {
						$errors[ $field_name ] = $message;
					}
				}
				return null;
			}
		};

		$normalized = array(
			'requesterName'    => $collect( static fn (): string => self::single_line( $input['requesterName'] ?? null, 120, true, 'requesterName' ) ),
			'requesterContact' => $collect( static fn (): string => self::single_line( $input['requesterContact'] ?? null, 160, true, 'requesterContact' ) ),
			'reason'           => $collect( static fn (): string => self::multiline( $input['reason'] ?? null, 1000, 'reason' ) ),
		);
		if ( array() !== $errors ) {
			self::throw_validation_errors( $errors );
		}
		return $normalized;
	}

	/**
	 * Strictly validate a visiting-speaker confirmation.
	 *
	 * @param array<string,mixed> $input Decrypted browser input.
	 * @return array<string,mixed> Normalized confirmation payload.
	 * @throws RuntimeException When required booleans are invalid.
	 */
	private function normalize_talk_payload( array $input ): array {
		self::assert_exact_keys( $input, array( 'talkNumber', 'title', 'songNumber', 'contact', 'hasMedia', 'mediaNotes', 'hospitality', 'notes' ) );
		if ( ! is_bool( $input['hasMedia'] ?? null ) || ! is_bool( $input['hospitality'] ?? null ) ) {
			throw new RuntimeException( 'talk-booleans-invalid' );
		}
		$has_media = (bool) $input['hasMedia'];
		$errors    = array();
		$collect   = static function ( callable $validator ) use ( &$errors ): mixed {
			try {
				return $validator();
			} catch ( Public_Form_Validation_Error $error ) {
				foreach ( $error->fields() as $field_name => $message ) {
					if ( ! isset( $errors[ $field_name ] ) ) {
						$errors[ $field_name ] = $message;
					}
				}
				return null;
			}
		};

		$talk_number = $collect( static fn (): ?int => self::bounded_int_or_null( $input['talkNumber'] ?? null, 1, 500, 'talkNumber' ) );
		$title       = $collect( static fn (): string => self::single_line( $input['title'] ?? null, 200, true, 'title' ) );
		$song_number = $collect( static fn (): ?int => self::bounded_int_or_null( $input['songNumber'] ?? null, 1, 200, 'songNumber' ) );
		if ( null === $song_number && ! isset( $errors['songNumber'] ) ) {
			$errors['songNumber'] = __( 'Enter a song number between 1 and 200.', 'clm-overseer-suite' );
		}
		$contact     = $collect( static fn (): string => self::single_line( $input['contact'] ?? null, 160, false, 'contact' ) );
		$media_notes = $collect( static fn (): string => self::multiline( $input['mediaNotes'] ?? null, 300, 'mediaNotes' ) );
		if ( $has_media && '' === $media_notes && ! isset( $errors['mediaNotes'] ) ) {
			$errors['mediaNotes'] = __( 'Describe the media you plan to use.', 'clm-overseer-suite' );
		}
		$notes = $collect( static fn (): string => self::multiline( $input['notes'] ?? null, 800, 'notes' ) );

		if ( array() !== $errors ) {
			self::throw_validation_errors( $errors );
		}
		return array(
			'talkNumber'  => $talk_number,
			'title'       => $title,
			'songNumber'  => $song_number,
			'contact'     => $contact,
			'hasMedia'    => $has_media,
			'mediaNotes'  => $media_notes,
			'hospitality' => (bool) $input['hospitality'],
			'notes'       => $notes,
		);
	}

	/**
	 * Validate a structured emergency address.
	 *
	 * @param mixed  $value  Submitted address object.
	 * @param string $prefix Optional parent field prefix (for example, `currentAddress`).
	 * @return array{line1:string,line2:string,unit:string,suburb:string,city:string,province:string,postalCode:string,country:string,latitude:?float,longitude:?float} Normalized address.
	 * @throws RuntimeException When the address is not an object.
	 */
	private static function address( mixed $value, string $prefix = '' ): array {
		if ( ! is_array( $value ) || array_is_list( $value ) ) {
			throw new RuntimeException( 'address-invalid' );
		}
		self::assert_exact_keys( $value, array( 'line1', 'line2', 'unit', 'suburb', 'city', 'province', 'postalCode', 'country', 'latitude', 'longitude' ) );
		$qualify = static fn ( string $name ): string => '' !== $prefix ? $prefix . '.' . $name : $name;
		$errors  = array();
		$collect = static function ( callable $validator ) use ( &$errors ): mixed {
			try {
				return $validator();
			} catch ( Public_Form_Validation_Error $error ) {
				foreach ( $error->fields() as $field_name => $message ) {
					if ( ! isset( $errors[ $field_name ] ) ) {
						$errors[ $field_name ] = $message;
					}
				}
				return null;
			}
		};

		$line1       = $collect( static fn (): string => self::single_line( $value['line1'] ?? null, 160, true, $qualify( 'line1' ) ) );
		$line2       = $collect( static fn (): string => self::single_line( $value['line2'] ?? null, 160, false, $qualify( 'line2' ) ) );
		$unit        = $collect( static fn (): string => self::single_line( $value['unit'] ?? null, 80, false, $qualify( 'unit' ) ) );
		$suburb      = $collect( static fn (): string => self::single_line( $value['suburb'] ?? null, 80, false, $qualify( 'suburb' ) ) );
		$city        = $collect( static fn (): string => self::single_line( $value['city'] ?? null, 80, true, $qualify( 'city' ) ) );
		$province    = $collect( static fn (): string => self::single_line( $value['province'] ?? null, 80, false, $qualify( 'province' ) ) );
		$postal_code = $collect( static fn (): string => self::single_line( $value['postalCode'] ?? null, 20, false, $qualify( 'postalCode' ) ) );
		$country     = $collect( static fn (): string => self::single_line( $value['country'] ?? null, 80, true, $qualify( 'country' ) ) );
		$lat_key     = $qualify( 'latitude' );
		$lon_key     = $qualify( 'longitude' );
		$latitude    = $collect( static fn (): ?float => self::bounded_float_or_null( $value['latitude'] ?? null, -90, 90, $lat_key ) );
		$longitude   = $collect( static fn (): ?float => self::bounded_float_or_null( $value['longitude'] ?? null, -180, 180, $lon_key ) );
		if ( ! isset( $errors[ $lat_key ] ) && ! isset( $errors[ $lon_key ] ) && ( null === $latitude ) !== ( null === $longitude ) ) {
			$missing_key            = null === $longitude ? $lon_key : $lat_key;
			$errors[ $missing_key ] = __( 'Enter both latitude and longitude, or leave both blank.', 'clm-overseer-suite' );
		}
		if ( array() !== $errors ) {
			self::throw_validation_errors( $errors );
		}
		return array(
			'line1'      => is_string( $line1 ) ? $line1 : '',
			'line2'      => is_string( $line2 ) ? $line2 : '',
			'unit'       => is_string( $unit ) ? $unit : '',
			'suburb'     => is_string( $suburb ) ? $suburb : '',
			'city'       => is_string( $city ) ? $city : '',
			'province'   => is_string( $province ) ? $province : '',
			'postalCode' => is_string( $postal_code ) ? $postal_code : '',
			'country'    => is_string( $country ) ? $country : '',
			'latitude'   => is_float( $latitude ) ? $latitude : null,
			'longitude'  => is_float( $longitude ) ? $longitude : null,
		);
	}

	/**
	 * Decrypt and authenticate a strict browser AES-GCM envelope.
	 *
	 * @param array<string,mixed> $envelope     Strict encrypted envelope.
	 * @param string              $key          Per-session transport key.
	 * @param string              $aad          Bound additional authenticated data.
	 * @param int                 $max_plaintext Maximum accepted plaintext bytes.
	 * @return string Authenticated plaintext.
	 * @throws RuntimeException When the envelope version or algorithm is invalid.
	 * @throws RuntimeException When required envelope strings are absent.
	 * @throws RuntimeException When envelope component lengths are invalid.
	 * @throws RuntimeException When authenticated decryption fails.
	 */
	private function decrypt_transport( array $envelope, string $key, string $aad, int $max_plaintext = self::MAX_TRANSPORT_PLAINTEXT ): string {
		self::assert_exact_keys( $envelope, array( 'v', 'alg', 'iv', 'ciphertext' ) );
		if ( 1 !== ( $envelope['v'] ?? null ) || self::TRANSPORT_ALG !== ( $envelope['alg'] ?? null ) ) {
			throw new RuntimeException( 'envelope-version-invalid' );
		}
		if ( ! is_string( $envelope['iv'] ?? null ) || ! is_string( $envelope['ciphertext'] ?? null ) ) {
			throw new RuntimeException( 'envelope-shape-invalid' );
		}
		$iv                 = self::base64url_decode( $envelope['iv'] );
		$ciphertext_and_tag = self::base64url_decode( $envelope['ciphertext'] );
		if ( $max_plaintext < 1 || $max_plaintext > self::MAX_MEDIA_TRANSPORT_PLAINTEXT || false === $iv || 12 !== strlen( $iv ) || false === $ciphertext_and_tag || strlen( $ciphertext_and_tag ) < 17 || strlen( $ciphertext_and_tag ) > $max_plaintext + 16 ) {
			throw new RuntimeException( 'envelope-length-invalid' );
		}
		$tag        = substr( $ciphertext_and_tag, -16 );
		$ciphertext = substr( $ciphertext_and_tag, 0, -16 );
		$plaintext  = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad );
		if ( false === $plaintext || strlen( $plaintext ) > $max_plaintext ) {
			throw new RuntimeException( 'envelope-authentication-failed' );
		}
		return $plaintext;
	}

	/**
	 * Reject smuggled identifiers and unrecognized future fields by default.
	 *
	 * @param array<string,mixed> $input   Submitted object.
	 * @param array<int,string>   $allowed Exact allowed key list.
	 * @throws RuntimeException When submitted keys do not match the schema.
	 */
	private static function assert_exact_keys( array $input, array $allowed ): void {
		$actual = array_keys( $input );
		sort( $actual );
		sort( $allowed );
		if ( $actual !== $allowed ) {
			throw new RuntimeException( 'schema-keys-invalid' );
		}
	}

	/**
	 * Normalize one bounded single-line text value.
	 *
	 * @param mixed  $value    Submitted value.
	 * @param int    $max      Maximum Unicode characters.
	 * @param bool   $required Whether an empty value is rejected.
	 * @param string $field    Optional form field key for structured validation errors.
	 * @return string Normalized text.
	 * @throws RuntimeException When the value is not valid UTF-8 text or an internal call fails length validation.
	 */
	private static function single_line( mixed $value, int $max, bool $required, string $field = '' ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			throw new RuntimeException( 'text-invalid' );
		}
		$value = trim( preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value ) ?? '' );
		$value = preg_replace( '/\s+/u', ' ', $value ) ?? '';
		if ( $required && '' === $value ) {
			if ( '' !== $field ) {
				self::throw_validation_errors(
					array( $field => __( 'This field is required.', 'clm-overseer-suite' ) )
				);
			}
			throw new RuntimeException( 'text-length-invalid' );
		}
		if ( self::text_length( $value ) > $max ) {
			if ( '' !== $field ) {
				self::throw_validation_errors(
					array(
						$field => sprintf(
							/* translators: %d: maximum character count */
							__( 'Must be %d characters or fewer.', 'clm-overseer-suite' ),
							$max
						),
					)
				);
			}
			throw new RuntimeException( 'text-length-invalid' );
		}
		return $value;
	}

	/**
	 * Normalize one bounded multiline text value.
	 *
	 * @param mixed  $value Submitted value.
	 * @param int    $max   Maximum Unicode characters.
	 * @param string $field Optional form field key for structured validation errors.
	 * @return string Normalized text.
	 * @throws RuntimeException When the value is not valid UTF-8 text or an internal call fails length validation.
	 */
	private static function multiline( mixed $value, int $max, string $field = '' ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			throw new RuntimeException( 'multiline-invalid' );
		}
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		$value = trim( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value ) ?? '' );
		if ( self::text_length( $value ) > $max ) {
			if ( '' !== $field ) {
				self::throw_validation_errors(
					array(
						$field => sprintf(
							/* translators: %d: maximum character count */
							__( 'Must be %d characters or fewer.', 'clm-overseer-suite' ),
							$max
						),
					)
				);
			}
			throw new RuntimeException( 'multiline-length-invalid' );
		}
		return $value;
	}

	/**
	 * Normalize an optional email address.
	 *
	 * @param mixed  $value Submitted value.
	 * @param string $field Optional form field key for structured validation errors.
	 * @return string Normalized lowercase address.
	 * @throws RuntimeException When an internal call receives an invalid email.
	 */
	private static function email( mixed $value, string $field = '' ): string {
		$value = self::single_line( $value, 120, false, $field );
		if ( '' !== $value && ! is_email( $value ) ) {
			if ( '' !== $field ) {
				self::throw_validation_errors(
					array( $field => __( 'Enter a valid email address.', 'clm-overseer-suite' ) )
				);
			}
			throw new RuntimeException( 'email-invalid' );
		}
		return strtolower( $value );
	}

	/**
	 * Normalize a conservative human-entered phone number.
	 *
	 * @param mixed  $value    Submitted value.
	 * @param bool   $required Whether an empty value is rejected.
	 * @param string $field    Optional form field key for structured validation errors.
	 * @return string Normalized phone number.
	 * @throws RuntimeException When an internal call receives an invalid phone number.
	 */
	private static function phone( mixed $value, bool $required, string $field = '' ): string {
		$value = self::single_line( $value, 40, $required, $field );
		if ( '' !== $value && 1 !== preg_match( '/^[0-9+().\-\s]{5,40}$/', $value ) ) {
			if ( '' !== $field ) {
				self::throw_validation_errors(
					array( $field => __( 'Use digits, spaces, or + ( ) . - only (5 to 40 characters).', 'clm-overseer-suite' ) )
				);
			}
			throw new RuntimeException( 'phone-invalid' );
		}
		return $value;
	}

	/**
	 * Validate an optional bounded integer.
	 *
	 * @param mixed  $value Submitted value.
	 * @param int    $min   Inclusive minimum.
	 * @param int    $max   Inclusive maximum.
	 * @param string $field Optional form field key for structured validation errors.
	 * @return int|null Validated integer.
	 * @throws RuntimeException When an internal call receives an out-of-bounds value.
	 */
	private static function bounded_int_or_null( mixed $value, int $min, int $max, string $field = '' ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			if ( '' !== $field ) {
				self::throw_validation_errors(
					array(
						$field => sprintf(
							/* translators: 1: minimum value, 2: maximum value */
							__( 'Enter a whole number between %1$d and %2$d.', 'clm-overseer-suite' ),
							$min,
							$max
						),
					)
				);
			}
			throw new RuntimeException( 'integer-invalid' );
		}
		return $value;
	}

	/**
	 * Validate an optional bounded finite number.
	 *
	 * @param mixed  $value Submitted value.
	 * @param float  $min   Inclusive minimum.
	 * @param float  $max   Inclusive maximum.
	 * @param string $field Optional form field key for structured validation errors.
	 * @return float|null Validated number.
	 * @throws RuntimeException When an internal call receives a non-numeric or out-of-bounds value.
	 */
	private static function bounded_float_or_null( mixed $value, float $min, float $max, string $field = '' ): ?float {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			if ( '' !== $field ) {
				self::throw_validation_errors(
					array(
						$field => sprintf(
							/* translators: 1: minimum value, 2: maximum value */
							__( 'Enter a number between %1$d and %2$d.', 'clm-overseer-suite' ),
							(int) $min,
							(int) $max
						),
					)
				);
			}
			throw new RuntimeException( 'number-invalid' );
		}
		$value = (float) $value;
		if ( ! is_finite( $value ) || $value < $min || $value > $max ) {
			if ( '' !== $field ) {
				self::throw_validation_errors(
					array(
						$field => sprintf(
							/* translators: 1: minimum value, 2: maximum value */
							__( 'Enter a number between %1$d and %2$d.', 'clm-overseer-suite' ),
							(int) $min,
							(int) $max
						),
					)
				);
			}
			throw new RuntimeException( 'number-range-invalid' );
		}
		return $value;
	}

	/**
	 * Throw a structured validation exception for a field map.
	 *
	 * @param array<string,string> $fields Map of field names to plain-language messages.
	 * @return never
	 * @throws Public_Form_Validation_Error Always thrown with the validated field map.
	 */
	private static function throw_validation_errors( array $fields ): never {
		$exception = new Public_Form_Validation_Error( $fields );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries plain-text JSON field messages, never raw HTML output.
		throw $exception;
	}

	/**
	 * Return the Unicode-aware length of normalized text.
	 *
	 * @param string $value Normalized UTF-8 text.
	 * @return int Character count.
	 */
	private static function text_length( string $value ): int {
		return mb_strlen( $value, 'UTF-8' );
	}

	/**
	 * Return the consent text displayed by the form and its storage hash.
	 *
	 * @return array{version:string,hash:string,text:string} Consent notice.
	 */
	private function consent_notice(): array {
		$version = $this->stored_consent_version();
		$version = (string) apply_filters( 'clm_public_emergency_consent_version', $version );
		// This text says "household" where all others say "family": its hash is kept
		// with every consent, so a new wording needs a new version and a decision.
		$text = (string) apply_filters(
			'clm_public_emergency_consent_text',
			__( 'I consent to the congregation processing and retaining the information I provide for emergency preparedness and response. I confirm that I am authorized to provide information about any minor children included in my household. Providing this information is voluntary. I may request access, correction, or deletion through the responsible party.', 'clm-overseer-suite' )
		);
		return array(
			'version' => self::single_line( $version, 80, true ),
			'hash'    => hash( 'sha256', $text ),
			'text'    => $text,
		);
	}

	/** Return the configured consent version or the reviewed default. */
	private function stored_consent_version(): string {
		global $wpdb;
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT setting_value FROM %i WHERE setting_key = %s',
				$this->table( 'settings' ),
				'emergencyConsentVersion'
			)
		);
		if ( ! is_string( $value ) ) {
			return self::CONSENT_VERSION;
		}
		try {
			$decoded = json_decode( $value, true, 8, JSON_THROW_ON_ERROR );
			return is_string( $decoded ) && '' !== $decoded ? $decoded : self::CONSENT_VERSION;
		} catch ( Throwable $error ) {
			return self::CONSENT_VERSION;
		}
	}

	/**
	 * Derive stable, record-bound transport AAD and return it to the browser.
	 *
	 * @param string   $purpose    Bound public-form purpose.
	 * @param string   $session_id Public session identifier.
	 * @param string   $target_id  Bound target identifier.
	 * @param int|null $group_id   Optional authoritative group scope.
	 * @return string Canonical JSON additional authenticated data.
	 * @throws RuntimeException When the AAD cannot be encoded.
	 */
	private function transport_aad( string $purpose, string $session_id, string $target_id, ?int $group_id ): string {
		$aad     = array(
			'v'       => 1,
			'site'    => get_current_blog_id() . ':' . hash( 'sha256', strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ),
			'purpose' => $purpose,
			'session' => $session_id,
			'target'  => hash( 'sha256', $target_id ),
			'group'   => $group_id,
		);
		$encoded = wp_json_encode( $aad, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $encoded ) ) {
			throw new RuntimeException( 'aad-encoding-failed' );
		}
		return $encoded;
	}

	/**
	 * Enforce same-origin fetches in addition to invite/session credentials.
	 *
	 * @param WP_REST_Request $request Public form request.
	 * @return bool Whether the request origin is canonical.
	 */
	private function is_same_origin( WP_REST_Request $request ): bool {
		$origin = trim( (string) $request->get_header( 'origin' ) );
		if ( '' === $origin ) {
			return false;
		}
		$expected = wp_parse_url( home_url( '/' ) );
		$actual   = wp_parse_url( $origin );
		if ( ! is_array( $expected ) || ! is_array( $actual ) ) {
			return false;
		}
		$normalize_port = static function ( array $url ): int {
			if ( isset( $url['port'] ) ) {
				return (int) $url['port'];
			}
			return ( $url['scheme'] ?? '' ) === 'https' ? 443 : 80;
		};
		$same           = strtolower( (string) ( $expected['scheme'] ?? '' ) ) === strtolower( (string) ( $actual['scheme'] ?? '' ) )
			&& strtolower( (string) ( $expected['host'] ?? '' ) ) === strtolower( (string) ( $actual['host'] ?? '' ) )
			&& $normalize_port( $expected ) === $normalize_port( $actual );
		$fetch_site     = strtolower( (string) $request->get_header( 'sec-fetch-site' ) );
		return $same && ( '' === $fetch_site || 'same-origin' === $fetch_site );
	}

	/** Mark standalone form routes private and send strict browser policy headers. */
	public function prepare_public_page(): void {
		if ( ! $this->is_public_page() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
		global $wp_query;
		if ( is_object( $wp_query ) ) {
			$wp_query->is_404 = false;
		}
		status_header( 200 );
		$this->send_security_headers( true );
	}

	/**
	 * Select a standalone template that does not load third-party assets.
	 *
	 * @param string $template Currently selected template.
	 * @return string Standalone CLM template when on a public form.
	 */
	public function select_template( string $template ): string {
		if ( ! $this->is_public_page() ) {
			return $template;
		}
		$standalone = dirname( __DIR__ ) . '/templates/public-form.php';
		return is_readable( $standalone ) ? $standalone : $template;
	}

	/**
	 * Keep the invitation forms and the privacy policy readable in Coming Soon mode.
	 *
	 * An invited speaker or family has no WordPress login, and the forms and the
	 * apps' privacy notice send people to the policy page. WordPress.com's
	 * priority-10 callback recomputes the incoming value, so registration
	 * deliberately runs later. Every other request keeps the host's decision.
	 *
	 * @param bool $show Whether the Coming Soon page should be shown.
	 */
	public static function filter_coming_soon_page( bool $show ): bool {
		if ( ! $show ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( $_SERVER['REQUEST_METHOD'] )
			: '';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return true;
		}
		return ! self::request_targets_form() && ! self::main_query_shows_privacy_policy();
	}

	/**
	 * Whether the request is for the exact address of the form it selects.
	 *
	 * The query variable is public routing state, so by itself it would also
	 * match at any other address. Messaging apps may add tracking parameters to
	 * an invitation link; the form reads only the part after "#". A site whose
	 * permalinks have no trailing slash can redirect the form to its address
	 * without one, so both spellings count.
	 */
	private static function request_targets_form(): bool {
		$path        = self::FORM_PATHS[ self::current_page_purpose() ] ?? '';
		$request_uri = $_SERVER['REQUEST_URI'] ?? null;
		if ( '' === $path || ! is_string( $request_uri ) ) {
			return false;
		}
		$expected = wp_parse_url( home_url( $path ), PHP_URL_PATH );
		return is_string( $expected )
			&& '' !== $expected
			&& in_array( explode( '?', $request_uri, 2 )[0], array( $expected, rtrim( $expected, '/' ) ), true );
	}

	/**
	 * Whether the page about to be shown is the published policy and nothing else.
	 *
	 * The address and the queried object are not enough: with "?page_id=" added
	 * to the policy's address, WordPress keeps the policy as the queried object
	 * but loads the other page. So the loaded post itself is checked too.
	 * WordPress picks the page template by the "pagename" variable, which a
	 * visitor can also set, so another page's name there is refused: that page's
	 * own template can hold text of its own.
	 */
	private static function main_query_shows_privacy_policy(): bool {
		global $wp_query;
		$page_id = (int) get_option( 'wp_page_for_privacy_policy', 0 );
		if (
			$page_id < 1
			|| ! $wp_query instanceof WP_Query
			|| ! $wp_query->is_page()
			|| $page_id !== (int) $wp_query->get_queried_object_id()
		) {
			return false;
		}
		$posts = is_array( $wp_query->posts ) ? array_values( $wp_query->posts ) : array();
		$page  = $posts[0] ?? null;
		return 1 === count( $posts )
			&& $page instanceof WP_Post
			&& $page_id === (int) $page->ID
			&& in_array( (string) $wp_query->get( 'pagename' ), array( '', $page->post_name ), true )
			&& 'publish' === $page->post_status
			&& '' === (string) $page->post_password;
	}

	/**
	 * Attach no-store and browser-policy headers to the public REST namespace.
	 *
	 * @param mixed           $response REST response before filtering.
	 * @param WP_REST_Server  $server   Active REST server.
	 * @param WP_REST_Request $request  Current REST request.
	 * @return mixed Filtered REST response.
	 */
	public function secure_rest_response( mixed $response, WP_REST_Server $server, WP_REST_Request $request ): mixed {
		if ( ! str_starts_with( $request->get_route(), '/' . self::REST_NAMESPACE . '/public/' ) || ! $response instanceof WP_REST_Response ) {
			return $response;
		}
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		return $response;
	}

	/**
	 * Send strict browser security headers for a standalone form.
	 *
	 * @param bool $html Whether to include the page content-security policy.
	 */
	private function send_security_headers( bool $html ): void {
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
		header( 'Pragma: no-cache', true );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true );
		header( 'Referrer-Policy: no-referrer', true );
		header( 'X-Content-Type-Options: nosniff', true );
		header( 'X-Frame-Options: DENY', true );
		header( 'Cross-Origin-Opener-Policy: same-origin', true );
		header( 'Cross-Origin-Resource-Policy: same-origin', true );
		header( 'Permissions-Policy: camera=(), geolocation=(), microphone=(), payment=(), usb=()', true );
		if ( Security_Hardening::request_is_https() ) {
			header( 'Strict-Transport-Security: max-age=31536000', true );
		}
		if ( $html ) {
			header( "Content-Security-Policy: default-src 'none'; base-uri 'none'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; img-src 'self' data:; object-src 'none'; script-src 'self'; style-src 'self'", true );
		}
	}

	/** Return whether the main query selects a standalone public form. */
	private function is_public_page(): bool {
		return in_array( get_query_var( self::QUERY_VAR ), array( self::PURPOSE_EMERGENCY, self::PURPOSE_TALK ), true );
	}

	/** Used by the standalone template. */
	public static function current_page_purpose(): string {
		$purpose = (string) get_query_var( self::QUERY_VAR );
		return in_array( $purpose, array( self::PURPOSE_EMERGENCY, self::PURPOSE_TALK ), true ) ? $purpose : '';
	}

	/**
	 * Build a plugin asset URL for the standalone template.
	 *
	 * @param string $relative Plugin-relative asset path.
	 * @return string Public plugin asset URL.
	 */
	public static function asset_url( string $relative ): string {
		$plugin_file = defined( 'CLM_OVERSEER_SUITE_FILE' ) ? CLM_OVERSEER_SUITE_FILE : dirname( __DIR__ ) . '/clm-overseer-suite.php';
		return plugins_url( ltrim( $relative, '/' ), $plugin_file );
	}

	/**
	 * Return the purpose-specific host-only session cookie name.
	 *
	 * @param string $purpose Bound public-form purpose.
	 * @return string Cookie name.
	 */
	private function session_cookie_name( string $purpose ): string {
		return self::PURPOSE_EMERGENCY === $purpose ? 'clm_emergency_form_session' : 'clm_talk_form_session';
	}

	/**
	 * Build a hardened form-session Set-Cookie value.
	 *
	 * @param string $purpose Bound public-form purpose.
	 * @param string $value   Opaque session secret, or empty to expire it.
	 * @param int    $max_age Cookie lifetime in seconds.
	 * @return string Set-Cookie header value.
	 */
	private function session_cookie_header( string $purpose, string $value, int $max_age ): string {
		$path = (string) wp_parse_url( rest_url( self::REST_NAMESPACE . '/public/' ), PHP_URL_PATH );
		if ( '' === $path ) {
			$path = '/';
		}
		$expires = gmdate( 'D, d M Y H:i:s', time() + $max_age ) . ' GMT';
		return sprintf(
			'%s=%s; Expires=%s; Max-Age=%d; Path=%s; Secure; HttpOnly; SameSite=Strict; Priority=High',
			$this->session_cookie_name( $purpose ),
			rawurlencode( $value ),
			$expires,
			$max_age,
			$path
		);
	}

	/**
	 * Resolve the allowlisted invitation table for a form purpose.
	 *
	 * @param string $purpose Bound public-form purpose.
	 * @return string Fully prefixed invitation table name.
	 */
	private function invite_table( string $purpose ): string {
		return self::PURPOSE_EMERGENCY === $purpose ? $this->table( 'emergency_invites' ) : $this->table( 'public_talk_invites' );
	}

	/**
	 * Resolve a fixed internal CLM table suffix.
	 *
	 * @param string $suffix Internal table suffix.
	 * @return string Fully prefixed table name.
	 */
	private function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'clm_' . $suffix;
	}

	/** Delete a bounded batch of expired public sessions. */
	private function opportunistic_session_cleanup(): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at < %s ORDER BY expires_at,id LIMIT 100',
				$this->table( 'public_sessions' ),
				gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS )
			)
		);
	}

	/**
	 * Load strict token-key material for public credentials.
	 *
	 * @return string Exactly 32 raw key bytes.
	 * @throws RuntimeException When the dedicated token key is unavailable.
	 */
	private static function token_key(): string {
		try {
			return Crypto::token_key_material();
		} catch ( \Throwable $error ) {
			throw new RuntimeException( 'CLM_TOKEN_KEY is not configured as exactly 32 random bytes.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception is chained for diagnostics, never rendered.
		}
	}

	/**
	 * Derive a purpose-separated credential hash.
	 *
	 * @param string $kind  Credential kind.
	 * @param string $value Opaque credential value.
	 * @return string Lowercase hash.
	 */
	private static function credential_hash( string $kind, string $value ): string {
		return hash_hmac( 'sha256', $kind . "\0" . $value, self::token_key() );
	}

	/**
	 * Encode binary protocol data as unpadded base64url.
	 *
	 * @param string $value Binary value.
	 * @return string Base64url text.
	 */
	private static function base64url_encode( string $value ): string {
		return Base64Url::encode( $value );
	}

	/**
	 * Strictly decode unpadded base64url protocol data.
	 *
	 * @param mixed $value Submitted encoded value.
	 * @return string|false Decoded bytes or false.
	 */
	private static function base64url_decode( mixed $value ): string|false {
		return is_string( $value ) ? Base64Url::decode( $value ) : false;
	}

	/**
	 * Check a base64url secret's exact decoded length.
	 *
	 * @param string $value Submitted secret.
	 * @param int    $bytes Required byte length.
	 * @return bool Whether the secret is well formed.
	 */
	private static function is_base64url_secret( string $value, int $bytes ): bool {
		$decoded = self::base64url_decode( $value );
		return false !== $decoded && strlen( $decoded ) === $bytes;
	}

	/**
	 * Normalize a nullable database group identifier.
	 *
	 * @param mixed $value Database value.
	 * @return int|null Normalized identifier.
	 */
	private static function nullable_int( mixed $value ): ?int {
		return null === $value ? null : (int) $value;
	}

	/**
	 * Check whether a talk may still accept a public confirmation.
	 *
	 * @param array<string,mixed> $talk Public-talk row.
	 * @return bool Whether the talk is invited/confirmed and not in the past.
	 */
	private static function talk_is_publicly_available( array $talk ): bool {
		$date   = (string) ( $talk['date'] ?? '' );
		$status = (string) ( $talk['status'] ?? '' );
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		$errors = DateTimeImmutable::getLastErrors();

		return Public_Talks::speaker_invites_enabled()
			&& in_array( $status, self::TALK_PUBLIC_STATUSES, true )
			&& false !== $parsed
			&& $parsed->format( 'Y-m-d' ) === $date
			&& ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) )
			&& $date >= current_datetime()->format( 'Y-m-d' );
	}

	/** Return the current UTC database timestamp. */
	private static function utc_database_time(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Return the oldest creation time of a session that still counts toward
	 * the per-invitation live-session cap.
	 *
	 * An extended session stays usable for up to MAX_SESSION_LIFETIME, but it
	 * holds a cap place only during its first SESSION_TTL.
	 *
	 * @return string UTC database timestamp; newer sessions count.
	 */
	private static function session_cap_cutoff(): string {
		return gmdate( 'Y-m-d H:i:s', time() - self::SESSION_TTL );
	}

	/**
	 * Render a validated UTC database timestamp as ISO-8601.
	 *
	 * @param string $value UTC database timestamp.
	 * @return string UTC ISO-8601 timestamp.
	 */
	private static function database_time_to_iso( string $value ): string {
		return str_replace( ' ', 'T', $value ) . 'Z';
	}

	/**
	 * Best-effort erase a temporary secret and clear the reference.
	 *
	 * @param mixed $value Temporary secret variable.
	 */
	private static function forget( mixed &$value ): void {
		if ( is_string( $value ) && function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $value );
		}
		$value = null;
	}

	/**
	 * Build a non-identifying rolling-budget key bound to the request source.
	 *
	 * @param string $kind Fixed abuse-control bucket kind.
	 * @return string Non-identifying source-bound bucket key.
	 */
	private static function source_failure_key( string $kind ): string {
		$source = Security_Hardening::abuse_control_source();
		return 'clm_public_form_' . substr(
			Crypto::token_hash( $kind . "\0" . $source, 'public-form.source-failures' ),
			0,
			40
		);
	}

	/**
	 * Atomically reserve one source-bound attempt before opening a transaction.
	 *
	 * @param string $key   Non-identifying source-bound bucket key.
	 * @param int    $limit Maximum active reservations retained.
	 * @return string|false|null Opaque reservation ID, false when full, or null
	 *                           when the abuse-control store is unavailable.
	 */
	private static function reserve_failure_budget( string $key, int $limit ): string|false|null {
		try {
			return Abuse_Control_Store::reserve(
				'public_forms',
				$key,
				$limit,
				self::ABUSE_CONTROL_WINDOW,
				self::ABUSE_CONTROL_CLOCK_SKEW,
				self::ABUSE_CONTROL_LOCK_TIMEOUT
			);
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'reservation_failed' );
			return null;
		}
	}

	/**
	 * Release only the current successful request's source reservation.
	 *
	 * @param string $key         Non-identifying source-bound bucket key.
	 * @param string $reservation Opaque reservation ID.
	 * @param int    $limit       Maximum active reservations retained.
	 */
	private static function release_failure_reservation( string $key, string $reservation, int $limit ): void {
		try {
			Abuse_Control_Store::release(
				'public_forms',
				$key,
				$reservation,
				$limit,
				self::ABUSE_CONTROL_WINDOW,
				self::ABUSE_CONTROL_CLOCK_SKEW,
				self::ABUSE_CONTROL_LOCK_TIMEOUT
			);
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'reservation_release_failed' );
		}
	}

	/**
	 * Build a non-identifying budget key bound to one authenticated form session.
	 *
	 * Call it only after the session cookie and CSRF value have authenticated,
	 * so request data alone can never create a bucket.
	 *
	 * @param string $kind         Fixed abuse-control bucket kind.
	 * @param string $session_hash Stored keyed hash of the session cookie.
	 * @return string Non-identifying session-bound bucket key.
	 */
	private static function session_budget_key( string $kind, string $session_hash ): string {
		return 'clm_public_session_' . substr(
			Crypto::token_hash( $kind . "\0" . $session_hash, 'public-form.session-budgets' ),
			0,
			40
		);
	}

	/**
	 * Atomically count one extension against a session's fixed allowance.
	 *
	 * Reservations last MAX_SESSION_LIFETIME, which is at least as long as the
	 * session can live, so a used extension is never handed back by time.
	 *
	 * @param string $key Non-identifying session-bound bucket key.
	 * @return array{reservation:string,active:int}|false|null Reservation and the
	 *         extensions now counted, false when the allowance is used up, or
	 *         null when the abuse-control store is unavailable.
	 */
	private static function reserve_session_extension( string $key ): array|false|null {
		try {
			return Abuse_Control_Store::reserve_counted(
				'public_forms',
				$key,
				self::MAX_EXTENSIONS_PER_SESSION,
				self::MAX_SESSION_LIFETIME,
				self::ABUSE_CONTROL_CLOCK_SKEW,
				self::ABUSE_CONTROL_LOCK_TIMEOUT
			);
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'extension_reservation_failed' );
			return null;
		}
	}

	/**
	 * Hand back the extension counted by a call that did not extend the session.
	 *
	 * @param string $key         Non-identifying session-bound bucket key.
	 * @param string $reservation Opaque reservation ID.
	 */
	private static function release_session_extension( string $key, string $reservation ): void {
		try {
			Abuse_Control_Store::release(
				'public_forms',
				$key,
				$reservation,
				self::MAX_EXTENSIONS_PER_SESSION,
				self::MAX_SESSION_LIFETIME,
				self::ABUSE_CONTROL_CLOCK_SKEW,
				self::ABUSE_CONTROL_LOCK_TIMEOUT
			);
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'extension_release_failed' );
		}
	}

	/**
	 * Claim one source/category/purpose audit write within the rolling window.
	 *
	 * @param string $key Non-identifying audit-gate bucket key.
	 * @return bool Whether this request claimed the gate.
	 */
	private static function claim_security_audit( string $key ): bool {
		try {
			return is_string(
				Abuse_Control_Store::reserve(
					'public_forms',
					'audit:' . $key,
					1,
					self::ABUSE_CONTROL_WINDOW,
					self::ABUSE_CONTROL_CLOCK_SKEW,
					self::ABUSE_CONTROL_LOCK_TIMEOUT
				)
			);
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'audit_claim_failed' );
			return false;
		}
	}

	/**
	 * Report a fixed internal abuse-control error without changing REST status.
	 *
	 * @param string $code Fixed internal diagnostic code.
	 */
	private static function report_abuse_control_error( string $code ): void {
		try {
			do_action( 'clm_overseer_internal_error', 'public_form_abuse_control', $code );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Record a privacy-minimized rejected public-form security event.
	 *
	 * @param string              $category Fixed security-event category.
	 * @param array<string,mixed> $context  Privacy-safe event context.
	 */
	public static function audit_security_event( string $category, array $context = array() ): void {
		$category = in_array( $category, self::SECURITY_AUDIT_CATEGORIES, true ) ? $category : 'unknown';
		$purpose  = isset( $context['purpose'] ) && in_array( $context['purpose'], array( self::PURPOSE_EMERGENCY, self::PURPOSE_TALK ), true )
			? $context['purpose']
			: 'unknown';
		try {
			$audit_key = self::source_failure_key( 'audit:' . $category . ':' . $purpose );
		} catch ( Throwable ) {
			self::report_abuse_control_error( 'audit_source_key_failed' );
			return;
		}
		if ( ! self::claim_security_audit( $audit_key ) ) {
			return;
		}
		self::write_audit( 'public_form.' . $category, 'public_form', $purpose, null, 'rejected' );
	}

	/**
	 * Write a best-effort audit for an already rejected request.
	 *
	 * @param string   $action   Audit action.
	 * @param string   $type     Object type.
	 * @param string   $id       Object identifier.
	 * @param int|null $group_id Optional authoritative group scope.
	 * @param string   $outcome  Audit outcome.
	 */
	private static function write_audit( string $action, string $type, string $id, ?int $group_id, string $outcome ): void {
		try {
			Audit::log( $action, $type, $id, $group_id, $outcome, array(), null );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Require the success audit associated with a public submission hook.
	 *
	 * @param string   $hook      Fixed post-commit compatibility hook.
	 * @param string   $target_id Bound target identifier.
	 * @param int|null $group_id  Optional authoritative group scope.
	 * @throws RuntimeException When the hook has no required audit mapping.
	 */
	private static function require_submission_audit( string $hook, string $target_id, ?int $group_id ): void {
		$definition = self::REQUIRED_SUBMISSION_AUDITS[ $hook ] ?? null;
		if ( ! is_array( $definition ) || 2 !== count( $definition ) ) {
			throw new RuntimeException( 'required-audit-action-invalid' );
		}
		self::require_audit( $definition[0], $definition[1], $target_id, $group_id );
	}

	/**
	 * Insert a required audit event in the caller's active database transaction.
	 *
	 * @param string              $action   Audit action.
	 * @param string              $type     Object type.
	 * @param string              $id       Object identifier.
	 * @param int|null            $group_id Optional authoritative group scope.
	 * @param array<string,mixed> $metadata Privacy-safe metadata.
	 * @throws RuntimeException When the audit service is unavailable.
	 * @throws RuntimeException When the audit insert does not produce an event.
	 */
	private static function require_audit( string $action, string $type, string $id, ?int $group_id, array $metadata = array() ): void {
		$event_id = Audit::log( $action, $type, $id, $group_id, 'success', $metadata, null );
		if ( false === $event_id || $event_id <= 0 ) {
			throw new RuntimeException( 'required-audit-write-failed' );
		}
	}

	/** Return the deliberately indistinguishable unavailable-link error. */
	private function unavailable(): WP_Error {
		return new WP_Error( 'clm_link_unavailable', __( 'This secure link is unavailable.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
	}

	/** Return a generic source-budget response without disclosing invite state. */
	private function rate_limited(): WP_Error {
		return new WP_Error( 'clm_link_rate_limited', __( 'This secure link is unavailable.', 'clm-overseer-suite' ), array( 'status' => 429 ) );
	}

	/** Return the deliberately generic invalid-request error. */
	private function invalid_request(): WP_Error {
		return new WP_Error( 'clm_invalid_request', __( 'The submitted information was invalid.', 'clm-overseer-suite' ), array( 'status' => 400 ) );
	}

	/**
	 * Return a structured post-decryption field validation error.
	 *
	 * @param Public_Form_Validation_Error $error Structured validation failure.
	 * @return WP_Error HTTP 400 response carrying safe field-level messages.
	 */
	private function validation_failed( Public_Form_Validation_Error $error ): WP_Error {
		$message = '' !== $error->getMessage()
			? $error->getMessage()
			: __( 'Please review the highlighted fields and try again.', 'clm-overseer-suite' );
		return new WP_Error(
			'clm_validation_failed',
			$message,
			array(
				'status' => 400,
				'fields' => $error->fields(),
			)
		);
	}
}
