<?php
/**
 * Standalone participant progressive-web-app shell.
 *
 * The initial document contains no participant or assignment data. A paired
 * browser retrieves its own data through the signed mobile API after the
 * external module establishes the device-bound connection.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use RuntimeException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/** Serve a private, same-origin shell for participant devices. */
final class Participant_Web_App {
	private const QUERY_VAR                  = 'clm_participant_web_app';
	private const RESOURCE_APP               = 'app';
	private const RESOURCE_MANIFEST          = 'manifest';
	private const RESOURCE_SERVICE_WORKER    = 'service-worker';
	private const RESOURCE_SCRIPT            = 'script';
	private const RESOURCE_CORE              = 'core';
	private const RESOURCE_ADMIN             = 'admin';
	private const RESOURCE_ADMIN_OPS         = 'admin-ops';
	private const RESOURCE_CONNECT           = 'connect';
	private const RESOURCE_HALL_ROTA         = 'hall-rota';
	private const APP_PATH                   = '/clm/app/';
	private const MANIFEST_PATH              = '/clm/app/manifest';
	private const SERVICE_WORKER_PATH        = '/clm/app/service-worker';
	private const SCRIPT_PATH                = '/clm/app/app';
	private const CORE_PATH                  = '/clm/app/core';
	private const ADMIN_PATH                 = '/clm/app/admin';
	private const ADMIN_OPS_PATH             = '/clm/app/admin-ops';
	private const CONNECT_PATH               = '/clm/connect/';
	private const HALL_ROTA_PATH             = '/clm/hall-rota/';
	private const LEGACY_MANIFEST_PATH       = '/clm/app/manifest.webmanifest';
	private const LEGACY_SERVICE_WORKER_PATH = '/clm/app/service-worker.js';
	private const LEGACY_SCRIPT_PATH         = '/clm/app/app.js';
	private const LEGACY_CORE_PATH           = '/clm/app/core-v1.js';
	private const LEGACY_ADMIN_PATH          = '/clm/app/admin.js';
	private const LEGACY_ADMIN_OPS_PATH      = '/clm/app/admin-ops.js';
	private const LEGACY_SCRIPT_QUERY        = '?ver=0.1.63';
	// The administrator module is the largest static file (785 KB in 0.1.328). A file over this
	// limit is answered 503, and the service worker then keeps every installed app on its old copy,
	// so ParticipantWebAppTest keeps each static file under three quarters of it.
	private const MAX_STATIC_RESOURCE_BYTES  = 1572864;
	private const MAX_CONNECT_SCRIPT_BYTES   = 16384;
	private const MAX_HALL_ROTA_SCRIPT_BYTES = 16384;

	/**
	 * Per-response CSP nonce for the participant app document.
	 *
	 * @var string
	 */
	private static string $csp_nonce = '';

	/**
	 * Exact resource whose complete response was prepared before status 200.
	 *
	 * @var string
	 */
	private static string $prepared_resource = '';

	/**
	 * Static resource prepared before WordPress sends the 200 response.
	 *
	 * @var string
	 */
	private static string $prepared_static_resource = '';

	/**
	 * Byte-exact static response body prepared before template inclusion.
	 *
	 * @var string|null
	 */
	private static ?string $prepared_static_body = null;

	/**
	 * Manifest JSON prepared before template inclusion.
	 *
	 * @var string|null
	 */
	private static ?string $prepared_manifest_body = null;

	/**
	 * Whether the prepared response matched If-None-Match and must emit no body.
	 *
	 * @var bool
	 */
	private static bool $prepared_not_modified = false;

	/**
	 * Register the participant web-app hooks.
	 *
	 * @return self Registered service.
	 */
	public static function register(): self {
		$service = new self();
		add_action( 'init', array( self::class, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( self::class, 'add_query_var' ) );
		add_action( 'template_redirect', array( self::class, 'prepare_page' ), 0 );
		add_filter( 'template_include', array( self::class, 'select_template' ), 99 );
		add_filter( 'a8c_show_coming_soon_page', array( self::class, 'filter_coming_soon_page' ), PHP_INT_MAX );
		add_filter( 'redirect_canonical', array( self::class, 'filter_canonical_redirect' ), PHP_INT_MAX, 2 );
		return $service;
	}

	/** Register public routes before WordPress rewrite rules are flushed. */
	public static function add_rewrite_rules(): void {
		add_rewrite_rule( '^clm/app/?$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_APP, 'top' );
		add_rewrite_rule( '^clm/app/manifest$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_MANIFEST, 'top' );
		add_rewrite_rule( '^clm/app/service-worker$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_SERVICE_WORKER, 'top' );
		add_rewrite_rule( '^clm/app/app$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_SCRIPT, 'top' );
		add_rewrite_rule( '^clm/app/core$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_CORE, 'top' );
		add_rewrite_rule( '^clm/app/admin$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_ADMIN, 'top' );
		add_rewrite_rule( '^clm/app/admin-ops$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_ADMIN_OPS, 'top' );
		// The landing page a connect link opens (see Mobile::create_connect_link).
		add_rewrite_rule( '^clm/connect/?$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_CONNECT, 'top' );
		// The hall rota's view-only link (see Hall_Rota_Link).
		add_rewrite_rule( '^clm/hall-rota/?$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_HALL_ROTA, 'top' );

		// Preserve clients that discovered the original dotted URLs on hosts
		// whose front controller receives file-looking requests.
		add_rewrite_rule( '^clm/app/manifest\.webmanifest$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_MANIFEST, 'top' );
		add_rewrite_rule( '^clm/app/service-worker\.js$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_SERVICE_WORKER, 'top' );
		add_rewrite_rule( '^clm/app/app\.js$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_SCRIPT, 'top' );
		add_rewrite_rule( '^clm/app/core-v1\.js$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_CORE, 'top' );
		add_rewrite_rule( '^clm/app/admin\.js$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_ADMIN, 'top' );
		add_rewrite_rule( '^clm/app/admin-ops\.js$', 'index.php?' . self::QUERY_VAR . '=' . self::RESOURCE_ADMIN_OPS, 'top' );
	}

	/**
	 * Register the participant-app query variable.
	 *
	 * @param array<int,string> $vars Public query variables.
	 * @return array<int,string> Query variables including the participant app.
	 */
	public static function add_query_var( array $vars ): array {
		if ( ! in_array( self::QUERY_VAR, $vars, true ) ) {
			$vars[] = self::QUERY_VAR;
		}
		return $vars;
	}

	/** Prepare a private standalone response and reject insecure origins. */
	public static function prepare_page(): void {
		self::clear_prepared_response();

		$resource = self::current_resource();
		if ( '' === $resource ) {
			return;
		}

		if ( ! self::secure_origin_available() ) {
			self::send_common_security_headers();
			header( "Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'", true );
			wp_die(
				esc_html__( 'The participant app is available only from the site’s canonical HTTPS address.', 'clm-overseer-suite' ),
				esc_html__( 'Secure app unavailable', 'clm-overseer-suite' ),
				array( 'response' => 503 )
			);
		}

		if ( ! self::regular_nonempty_file( self::template_path( $resource ) ) ) {
			self::resource_unavailable();
			return;
		}

		$etag = '';
		if ( self::is_static_resource( $resource ) ) {
			$body = self::load_static_resource( $resource );
			if ( null === $body ) {
				self::resource_unavailable();
				return;
			}
			self::$prepared_static_resource = $resource;
			self::$prepared_static_body     = $body;
			if ( self::is_revalidatable_resource( $resource ) ) {
				$etag = '"' . hash( 'sha256', $body ) . '"';
			}
		} elseif ( ! self::regular_nonempty_file( self::resource_path( $resource ) ) ) {
			self::resource_unavailable();
			return;
		} elseif ( self::RESOURCE_MANIFEST === $resource ) {
			$body = self::load_manifest_body();
			if ( null === $body ) {
				self::resource_unavailable();
				return;
			}
			self::$prepared_manifest_body = $body;
			$etag                         = '"' . hash( 'sha256', $body ) . '"';
		}

		if ( in_array( $resource, array( self::RESOURCE_APP, self::RESOURCE_CONNECT, self::RESOURCE_HALL_ROTA ), true ) ) {
			try {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- CSP nonces use standard base64 encoding, not code obfuscation.
				self::$csp_nonce = rtrim( base64_encode( random_bytes( 24 ) ), '=' );
			} catch ( Throwable $error ) {
				unset( $error );
				self::send_common_security_headers();
				header( "Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'", true );
				wp_die(
					esc_html__( 'The participant app could not establish a secure browser session.', 'clm-overseer-suite' ),
					esc_html__( 'App unavailable', 'clm-overseer-suite' ),
					array( 'response' => 503 )
				);
			}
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

		self::$prepared_resource = $resource;
		if ( '' !== $etag && self::if_none_match_matches( $etag ) ) {
			self::$prepared_not_modified = true;
			status_header( 304 );
			self::send_resource_headers( $resource, $etag );
			return;
		}

		status_header( 200 );
		self::send_resource_headers( $resource, $etag );
	}

	/**
	 * Select a standalone template without invoking the active theme.
	 *
	 * @param string $template Currently selected WordPress template.
	 * @return string Participant resource template or the original template.
	 */
	public static function select_template( string $template ): string {
		$resource = self::current_resource();
		if ( '' === $resource && '' === self::$prepared_resource ) {
			return $template;
		}
		if ( '' === self::$prepared_resource || $resource !== self::$prepared_resource ) {
			self::resource_unavailable();
			return '';
		}
		$standalone = self::template_path( $resource );
		if ( ! self::regular_nonempty_file( $standalone ) ) {
			self::resource_unavailable();
			return '';
		}
		return $standalone;
	}

	/**
	 * Return the allowlisted resource bound to its exact public request target.
	 *
	 * The query variable is public WordPress routing state, so it is never
	 * sufficient by itself. Binding it to the untouched request target prevents
	 * a caller from serving the standalone shell at another public URL by adding
	 * ?clm_participant_web_app=app. The sole query-bearing target is the exact
	 * version URL emitted by the original 0.1.63 shell during an upgrade.
	 */
	public static function current_resource(): string {
		$resource = (string) get_query_var( self::QUERY_VAR );
		return self::request_targets_resource( $resource ) ? $resource : '';
	}

	/**
	 * Keep an exact participant resource available through WordPress.com Coming Soon.
	 *
	 * WordPress.com's priority-10 callback recomputes the incoming value, so
	 * registration deliberately runs later. Every unrelated request preserves
	 * the host's decision.
	 *
	 * @param bool $show Whether the Coming Soon page should be shown.
	 */
	public static function filter_coming_soon_page( bool $show ): bool {
		return '' !== self::current_resource() ? false : $show;
	}

	/**
	 * Prevent trailing-slash redirects for exact extensionless resources only.
	 *
	 * @param string|false $redirect_url  Canonical redirect selected by WordPress.
	 * @param string       $requested_url Requested URL supplied by WordPress.
	 * @return string|false Original redirect, or false for an exact app resource.
	 */
	public static function filter_canonical_redirect( string|false $redirect_url, string $requested_url ): string|false {
		unset( $requested_url );
		return '' !== self::current_resource() ? false : $redirect_url;
	}

	/**
	 * Output one allowlisted JavaScript resource through the PHP template loader.
	 *
	 * WordPress 6.9 and newer include only .php or .html template paths. The
	 * wrapper therefore calls this renderer instead of returning a .js or .mjs
	 * path from template_include. The selected path remains a closed match list.
	 */
	public static function render_static_resource(): void {
		$resource = self::current_resource();
		if ( ! self::is_static_resource( $resource ) ) {
			if ( '' !== self::$prepared_static_resource || null !== self::$prepared_static_body ) {
				self::resource_unavailable();
			}
			return;
		}
		if (
			$resource !== self::$prepared_resource
			|| $resource !== self::$prepared_static_resource
			|| null === self::$prepared_static_body
		) {
			self::resource_unavailable();
			return;
		}

		if ( self::$prepared_not_modified ) {
			self::clear_prepared_response();
			return;
		}

		$body = self::$prepared_static_body;
		self::clear_prepared_response();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Preloaded immutable JavaScript must remain byte-exact.
		echo $body;
	}

	/** Return whether the manifest response was already prepared by prepare_page(). */
	public static function is_manifest_prepared(): bool {
		return self::RESOURCE_MANIFEST === self::$prepared_resource && null !== self::$prepared_manifest_body;
	}

	/** Output the prepared manifest JSON, or nothing when responding with 304 Not Modified. */
	public static function render_prepared_manifest(): void {
		if ( ! self::is_manifest_prepared() ) {
			return;
		}
		if ( self::$prepared_not_modified ) {
			self::clear_prepared_response();
			return;
		}
		$body = self::$prepared_manifest_body;
		self::clear_prepared_response();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pre-rendered JSON manifest must remain byte-exact.
		echo $body;
	}

	/**
	 * Return the current response nonce for the standalone module script.
	 *
	 * @throws RuntimeException When called before the app response is prepared.
	 */
	public static function csp_nonce(): string {
		if ( '' === self::$csp_nonce ) {
			throw new RuntimeException( 'participant-app-csp-nonce-unavailable' );
		}
		return self::$csp_nonce;
	}

	/** Return the canonical participant app URL. */
	public static function app_url(): string {
		return self::secure_same_origin_url( home_url( self::APP_PATH ) );
	}

	/**
	 * Return the canonical connect-link landing page URL.
	 *
	 * A connect link is this address followed by "#" and the one-time code,
	 * so the code never reaches the web server or its access logs.
	 */
	public static function connect_url(): string {
		return self::secure_same_origin_url( home_url( self::CONNECT_PATH ) );
	}

	/**
	 * Return the connect page's small script, or null when it cannot be read safely.
	 *
	 * The template inlines it under the page's CSP nonce, so the page makes no
	 * further request that could carry the code.
	 */
	public static function connect_script(): ?string {
		try {
			$asset_root = realpath( dirname( __DIR__ ) . '/assets' );
			$path       = realpath( dirname( __DIR__ ) . '/assets/connect-link.js' );
			if (
				! is_string( $asset_root )
				|| ! is_string( $path )
				|| dirname( $path ) !== $asset_root
				|| ! self::regular_nonempty_file( $path )
			) {
				return null;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A fixed local asset is read whole and failures are handled.
			$body = @file_get_contents( $path );
			if ( ! is_string( $body ) || '' === $body || strlen( $body ) > self::MAX_CONNECT_SCRIPT_BYTES || str_contains( $body, '</script' ) ) {
				return null;
			}
			return $body;
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * Return the canonical address of the hall rota's view-only page.
	 *
	 * The view-only link is this address followed by "#k=" and its key, so
	 * the key never reaches the web server or its access logs.
	 */
	public static function hall_rota_url(): string {
		return self::secure_same_origin_url( home_url( self::HALL_ROTA_PATH ) );
	}

	/**
	 * Return the hall rota page's small script, or null when it cannot be read safely.
	 *
	 * The template inlines it under the page's CSP nonce.
	 */
	public static function hall_rota_script(): ?string {
		try {
			$asset_root = realpath( dirname( __DIR__ ) . '/assets' );
			$path       = realpath( dirname( __DIR__ ) . '/assets/hall-rota.js' );
			if (
				! is_string( $asset_root )
				|| ! is_string( $path )
				|| dirname( $path ) !== $asset_root
				|| ! self::regular_nonempty_file( $path )
			) {
				return null;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A fixed local asset is read whole and failures are handled.
			$body = @file_get_contents( $path );
			if ( ! is_string( $body ) || '' === $body || strlen( $body ) > self::MAX_HALL_ROTA_SCRIPT_BYTES || str_contains( $body, '</script' ) ) {
				return null;
			}
			return $body;
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/** Return the canonical participant manifest URL. */
	public static function manifest_url(): string {
		return self::secure_same_origin_url( home_url( self::MANIFEST_PATH ) );
	}

	/** Return the canonical participant service-worker URL. */
	public static function service_worker_url(): string {
		return self::secure_same_origin_url( home_url( self::SERVICE_WORKER_PATH ) );
	}

	/** Return the canonical participant app module URL. */
	public static function script_url(): string {
		return self::secure_same_origin_url( home_url( self::SCRIPT_PATH ) );
	}

	/** Return the canonical participant shared core module URL. */
	public static function core_url(): string {
		return self::secure_same_origin_url( home_url( self::CORE_PATH ) );
	}

	/** Return the canonical signed mobile API namespace for the participant app. */
	public static function rest_root_url(): string {
		return self::secure_rest_root_url( rest_url( 'clm-mobile/v1/' ) );
	}

	/**
	 * Build an allowlisted, same-origin plugin asset URL.
	 *
	 * @param string $relative Plugin-relative asset path.
	 * @throws RuntimeException When the asset is not allowlisted or same-origin.
	 */
	public static function asset_url( string $relative ): string {
		$relative = ltrim( $relative, '/' );
		$allowed  = array(
			'assets/participant-web-app.css',
			'assets/participant-app-icon.svg',
			'assets/participant-app-icon-180.png',
			'assets/participant-app-icon-192.png',
			'assets/participant-app-icon-512.png',
		);
		if ( ! in_array( $relative, $allowed, true ) ) {
			throw new RuntimeException( 'participant-app-asset-not-allowed' );
		}
		$plugin_file = defined( 'CLM_OVERSEER_SUITE_FILE' ) ? CLM_OVERSEER_SUITE_FILE : dirname( __DIR__ ) . '/clm-overseer-suite.php';
		return self::secure_same_origin_url( plugins_url( $relative, $plugin_file ) );
	}

	/**
	 * Return the PHP/HTML template accepted by the WordPress template loader.
	 *
	 * @param string $resource_name Allowlisted participant resource name.
	 */
	private static function template_path( string $resource_name ): string {
		$root = dirname( __DIR__ );
		return match ( $resource_name ) {
			self::RESOURCE_APP => $root . '/templates/participant-web-app.php',
			self::RESOURCE_MANIFEST => $root . '/templates/participant-web-manifest.php',
			self::RESOURCE_CONNECT => $root . '/templates/connect-link.php',
			self::RESOURCE_HALL_ROTA => $root . '/templates/hall-rota.php',
			self::RESOURCE_SERVICE_WORKER,
			self::RESOURCE_SCRIPT,
			self::RESOURCE_CORE,
			self::RESOURCE_ADMIN,
			self::RESOURCE_ADMIN_OPS => $root . '/templates/participant-web-static-resource.php',
			default => '',
		};
	}

	/**
	 * Return the immutable source selected by the allowlisted resource name.
	 *
	 * @param string $resource_name Allowlisted participant resource name.
	 */
	private static function resource_path( string $resource_name ): string {
		$root = dirname( __DIR__ );
		return match ( $resource_name ) {
			self::RESOURCE_APP => $root . '/templates/participant-web-app.php',
			self::RESOURCE_MANIFEST => $root . '/templates/participant-web-manifest.php',
			self::RESOURCE_CONNECT => $root . '/templates/connect-link.php',
			self::RESOURCE_HALL_ROTA => $root . '/templates/hall-rota.php',
			self::RESOURCE_SERVICE_WORKER => $root . '/assets/participant-service-worker.js',
			self::RESOURCE_SCRIPT => $root . '/assets/participant-web-app.mjs',
			self::RESOURCE_CORE => $root . '/assets/participant-web-core-v1.mjs',
			self::RESOURCE_ADMIN => $root . '/assets/admin-web-app.mjs',
			self::RESOURCE_ADMIN_OPS => $root . '/assets/admin-web-ops.mjs',
			default => '',
		};
	}

	/**
	 * Return whether a resource is one of the immutable scripts.
	 *
	 * @param string $resource_name Candidate resource name.
	 */
	private static function is_static_resource( string $resource_name ): bool {
		return in_array(
			$resource_name,
			array( self::RESOURCE_SERVICE_WORKER, self::RESOURCE_SCRIPT, self::RESOURCE_CORE, self::RESOURCE_ADMIN, self::RESOURCE_ADMIN_OPS ),
			true
		);
	}

	/**
	 * Return whether a resource is data-empty and safe to revalidate with ETag.
	 *
	 * @param string $resource_name Candidate resource name.
	 */
	private static function is_revalidatable_resource( string $resource_name ): bool {
		return in_array(
			$resource_name,
			array( self::RESOURCE_SCRIPT, self::RESOURCE_CORE, self::RESOURCE_ADMIN, self::RESOURCE_ADMIN_OPS, self::RESOURCE_MANIFEST ),
			true
		);
	}

	/** Render the manifest template once into a string so a strong ETag can be computed. */
	private static function load_manifest_body(): ?string {
		$level = ob_get_level();
		ob_start();
		try {
			require dirname( __DIR__ ) . '/templates/participant-web-manifest.php';
			$body = ob_get_clean();
		} catch ( Throwable $error ) {
			unset( $error );
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			return null;
		}
		return is_string( $body ) && '' !== $body ? $body : null;
	}

	/**
	 * Return whether the incoming If-None-Match header matches a strong ETag.
	 *
	 * @param string $etag Quoted strong ETag for the current representation.
	 */
	private static function if_none_match_matches( string $etag ): bool {
		if ( ! isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) || ! is_string( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) {
			return false;
		}
		$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) );
		if ( '' === $header ) {
			return false;
		}
		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( '*' === $candidate ) {
				return true;
			}
			if ( str_starts_with( $candidate, 'W/' ) ) {
				$candidate = substr( $candidate, 2 );
			}
			if ( hash_equals( $etag, $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/** Forget all prepared response state before another resource can observe it. */
	private static function clear_prepared_response(): void {
		self::$csp_nonce                = '';
		self::$prepared_resource        = '';
		self::$prepared_static_resource = '';
		self::$prepared_static_body     = null;
		self::$prepared_manifest_body   = null;
		self::$prepared_not_modified    = false;
	}

	/**
	 * Return whether a fixed plugin file is a readable, non-empty regular file.
	 *
	 * @param string $path Fixed plugin path.
	 */
	private static function regular_nonempty_file( string $path ): bool {
		try {
			if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
				return false;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed immutable-file stat is handled as unavailable.
			$size = @filesize( $path );
			return is_int( $size ) && 0 < $size;
		} catch ( Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * Load one fixed JavaScript source completely before any success response.
	 *
	 * @param string $resource_name Allowlisted static resource name.
	 */
	private static function load_static_resource( string $resource_name ): ?string {
		if ( ! self::is_static_resource( $resource_name ) ) {
			return null;
		}

		try {
			$asset_root = realpath( dirname( __DIR__ ) . '/assets' );
			$path       = realpath( self::resource_path( $resource_name ) );
			if (
				! is_string( $asset_root )
				|| ! is_string( $path )
				|| dirname( $path ) !== $asset_root
				|| ! self::regular_nonempty_file( $path )
			) {
				return null;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed immutable-file stat is handled as unavailable.
			$expected_size = @filesize( $path );
			if (
				! is_int( $expected_size )
				|| 0 >= $expected_size
				|| self::MAX_STATIC_RESOURCE_BYTES < $expected_size
			) {
				return null;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A fixed local asset is preloaded atomically and failures are handled.
			$body = @file_get_contents( $path );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed immutable-file stat is handled as unavailable.
			$final_size = @filesize( $path );
			if (
				! is_string( $body )
				|| '' === $body
				|| ! is_int( $final_size )
				|| $expected_size !== $final_size
				|| strlen( $body ) !== $expected_size
			) {
				return null;
			}
			return $body;
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/** Terminate an exact resource request without exposing filesystem details. */
	private static function resource_unavailable(): void {
		self::clear_prepared_response();
		self::send_common_security_headers();
		header( "Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'", true );
		wp_die(
			esc_html__( 'The participant app could not be loaded safely. Ask the site administrator to verify the plugin installation.', 'clm-overseer-suite' ),
			esc_html__( 'App unavailable', 'clm-overseer-suite' ),
			array( 'response' => 503 )
		);
	}

	/**
	 * Return whether the raw request target exactly names the selected resource.
	 *
	 * @param string $resource_name Candidate resource selected by WordPress.
	 */
	private static function request_targets_resource( string $resource_name ): bool {
		$paths = array(
			self::RESOURCE_APP            => array( self::APP_PATH ),
			self::RESOURCE_MANIFEST       => array( self::MANIFEST_PATH, self::LEGACY_MANIFEST_PATH ),
			self::RESOURCE_SERVICE_WORKER => array( self::SERVICE_WORKER_PATH, self::LEGACY_SERVICE_WORKER_PATH ),
			self::RESOURCE_SCRIPT         => array( self::SCRIPT_PATH, self::LEGACY_SCRIPT_PATH ),
			self::RESOURCE_CORE           => array( self::CORE_PATH, self::LEGACY_CORE_PATH ),
			self::RESOURCE_ADMIN          => array( self::ADMIN_PATH, self::LEGACY_ADMIN_PATH ),
			self::RESOURCE_ADMIN_OPS      => array( self::ADMIN_OPS_PATH, self::LEGACY_ADMIN_OPS_PATH ),
			self::RESOURCE_CONNECT        => array( self::CONNECT_PATH ),
			self::RESOURCE_HALL_ROTA      => array( self::HALL_ROTA_PATH ),
		);
		if ( ! isset( $paths[ $resource_name ] ) ) {
			return false;
		}

		$method      = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( $_SERVER['REQUEST_METHOD'] )
			: '';
		$request_uri = $_SERVER['REQUEST_URI'] ?? null;
		if (
			! in_array( $method, array( 'GET', 'HEAD' ), true )
			|| ! is_string( $request_uri )
			|| ! str_starts_with( $request_uri, '/' )
			|| str_starts_with( $request_uri, '//' )
		) {
			return false;
		}

		foreach ( $paths[ $resource_name ] as $path ) {
			$expected_path = wp_parse_url( home_url( $path ), PHP_URL_PATH );
			if ( ! is_string( $expected_path ) || '' === $expected_path ) {
				continue;
			}
			if ( $request_uri === $expected_path ) {
				return true;
			}
			// Messaging apps may add tracking parameters to a shared link. The
			// connect and hall rota pages read only the part after "#", so any
			// query is harmless on their one exact path.
			if ( in_array( $resource_name, array( self::RESOURCE_CONNECT, self::RESOURCE_HALL_ROTA ), true ) && str_starts_with( $request_uri, $expected_path . '?' ) ) {
				return true;
			}
			if (
				self::RESOURCE_SCRIPT === $resource_name
				&& self::LEGACY_SCRIPT_PATH === $path
				&& $request_uri === $expected_path . self::LEGACY_SCRIPT_QUERY
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Send response headers shared by every participant-app resource.
	 *
	 * @param bool $revalidatable Whether the resource allows private ETag revalidation.
	 * @param bool $allow_camera  Whether the resource may request same-origin camera access (QR pairing).
	 */
	private static function send_common_security_headers( bool $revalidatable = false, bool $allow_camera = false ): void {
		if ( $revalidatable ) {
			header( 'Cache-Control: private, no-cache', true );
			header( 'Vary: Accept-Encoding', true );
		} else {
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
			header( 'Pragma: no-cache', true );
			header( 'Expires: 0', true );
		}
		header( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true );
		header( 'Referrer-Policy: no-referrer', true );
		header( 'X-Content-Type-Options: nosniff', true );
		header( 'X-Frame-Options: DENY', true );
		header( 'Cross-Origin-Opener-Policy: same-origin', true );
		header( 'Cross-Origin-Resource-Policy: same-origin', true );
		$camera_policy = $allow_camera ? 'camera=(self)' : 'camera=()';
		header( 'Permissions-Policy: ' . $camera_policy . ', geolocation=(), microphone=(), payment=(), usb=()', true );
		if ( Security_Hardening::request_is_https() ) {
			header( 'Strict-Transport-Security: max-age=31536000', true );
		}
	}

	/**
	 * Send resource-specific content types and content-security policies.
	 *
	 * @param string $resource_name Allowlisted participant resource name.
	 * @param string $etag          Optional strong ETag for revalidatable resources.
	 */
	private static function send_resource_headers( string $resource_name, string $etag = '' ): void {
		$revalidatable = self::is_revalidatable_resource( $resource_name );
		self::send_common_security_headers( $revalidatable, self::RESOURCE_APP === $resource_name );
		if ( $revalidatable && '' !== $etag ) {
			header( 'ETag: ' . $etag, true );
		}
		if ( self::RESOURCE_APP === $resource_name ) {
			header( 'Content-Type: text/html; charset=UTF-8', true );
			// img-src blob: lets the S-12 territory map show: the app fetches the
			// signed JPEG itself and shows it from memory through a blob: URL,
			// which 'self' does not cover.
			header(
				"Content-Security-Policy: default-src 'none'; base-uri 'none'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; img-src 'self' blob:; manifest-src 'self'; object-src 'none'; script-src 'nonce-" . self::csp_nonce() . "' 'strict-dynamic'; style-src 'self'; worker-src 'self'",
				true
			);
			return;
		}
		if ( self::RESOURCE_CONNECT === $resource_name ) {
			header( 'Content-Type: text/html; charset=UTF-8', true );
			// No connect-src: the page never sends the code anywhere. It only
			// hands it to the app through the "Open in the app" link.
			header(
				"Content-Security-Policy: default-src 'none'; base-uri 'none'; connect-src 'none'; form-action 'none'; frame-ancestors 'none'; img-src 'self'; object-src 'none'; script-src 'nonce-" . self::csp_nonce() . "'; style-src 'nonce-" . self::csp_nonce() . "'",
				true
			);
			return;
		}
		if ( self::RESOURCE_HALL_ROTA === $resource_name ) {
			header( 'Content-Type: text/html; charset=UTF-8', true );
			// connect-src 'self': the page sends its key to this site's REST
			// API, in a request body, and nowhere else.
			header(
				"Content-Security-Policy: default-src 'none'; base-uri 'none'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; img-src 'self'; object-src 'none'; script-src 'nonce-" . self::csp_nonce() . "'; style-src 'nonce-" . self::csp_nonce() . "'",
				true
			);
			return;
		}
		if ( self::RESOURCE_MANIFEST === $resource_name ) {
			header( 'Content-Type: application/manifest+json; charset=UTF-8', true );
			header( "Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; img-src 'self'", true );
			return;
		}

		header( 'Content-Type: application/javascript; charset=UTF-8', true );
		header( "Content-Security-Policy: default-src 'none'; connect-src 'self'; script-src 'none'; object-src 'none'", true );
		if ( self::RESOURCE_SERVICE_WORKER === $resource_name ) {
			$scope_path = (string) wp_parse_url( self::app_url(), PHP_URL_PATH );
			header( 'Service-Worker-Allowed: ' . ( '' !== $scope_path ? $scope_path : self::APP_PATH ), true );
		}
	}

	/** Return whether WordPress and the current request use canonical HTTPS. */
	private static function secure_origin_available(): bool {
		if ( ! Security_Hardening::request_is_https() ) {
			return false;
		}
		$home = wp_parse_url( home_url( '/' ) );
		return is_array( $home )
			&& 'https' === strtolower( (string) ( $home['scheme'] ?? '' ) )
			&& '' !== (string) get_option( 'permalink_structure', '' )
			&& '' !== (string) ( $home['host'] ?? '' )
			&& ! isset( $home['user'] )
			&& ! isset( $home['pass'] )
			&& ! isset( $home['fragment'] );
	}

	/**
	 * Require an HTTPS URL on the configured WordPress origin.
	 *
	 * @param string $url URL to validate.
	 * @throws RuntimeException When the URL is not canonical and same-origin.
	 */
	private static function secure_same_origin_url( string $url ): string {
		if ( ! self::secure_origin_available() ) {
			throw new RuntimeException( 'participant-app-https-origin-required' );
		}
		$expected = wp_parse_url( home_url( '/' ) );
		$actual   = wp_parse_url( $url );
		$port     = static fn ( array $parts ): int => isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		if (
			! is_array( $expected )
			|| ! is_array( $actual )
			|| 'https' !== strtolower( (string) ( $actual['scheme'] ?? '' ) )
			|| 0 !== strcasecmp( (string) ( $expected['host'] ?? '' ), (string) ( $actual['host'] ?? '' ) )
			|| $port( $expected ) !== $port( $actual )
			|| isset( $actual['user'] )
			|| isset( $actual['pass'] )
			|| isset( $actual['fragment'] )
		) {
			throw new RuntimeException( 'participant-app-canonical-origin-required' );
		}
		return $url;
	}

	/**
	 * Require the exact path-style REST namespace accepted by the web client.
	 *
	 * Prefixes remain flexible for subdirectory installations and path-style
	 * WordPress REST front controllers. The namespace itself, trailing slash,
	 * URL normalization, and lack of query data are fixed.
	 *
	 * @param string $url REST namespace URL to validate.
	 * @throws RuntimeException When the namespace cannot be used by the web app.
	 */
	private static function secure_rest_root_url( string $url ): string {
		$url   = self::secure_same_origin_url( $url );
		$parts = wp_parse_url( $url );
		$path  = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';
		if (
			! is_array( $parts )
			|| isset( $parts['query'] )
			|| isset( $parts['fragment'] )
			|| ! str_starts_with( $path, '/' )
			|| ! str_ends_with( $path, '/clm-mobile/v1/' )
			|| ( '/' . trim( $path, '/' ) . '/' ) !== $path
			|| str_contains( $path, '//' )
			|| str_contains( $path, '\\' )
			|| str_contains( $path, '%' )
			|| str_contains( '/' . trim( $path, '/' ) . '/', '/./' )
			|| str_contains( '/' . trim( $path, '/' ) . '/', '/../' )
		) {
			throw new RuntimeException( 'participant-app-rest-root-invalid' );
		}
		return $url;
	}
}
