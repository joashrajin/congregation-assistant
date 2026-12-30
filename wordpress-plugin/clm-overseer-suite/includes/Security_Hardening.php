<?php
/**
 * Security headers, Site Health checks, and conservative online defaults.
 *
 * @package CLM_Overseer_Suite
 */

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Db;

defined( 'ABSPATH' ) || exit;

/** Apply conservative network defaults and expose deployment health checks. */
final class Security_Hardening {
	/**
	 * Determine whether provider-specific WordPress.com disclosures are accurate.
	 *
	 * Known WordPress.com hostnames are detected automatically. A site using a
	 * custom domain must define `CLM_HOSTED_ON_WORDPRESS_COM` as the boolean
	 * `true`; defining it as `false` overrides automatic detection. This flag is
	 * disclosure metadata only and does not relax any security control.
	 *
	 * @return bool Whether this installation is identified as WordPress.com-hosted.
	 */
	public static function wordpress_com_hosted(): bool {
		if ( defined( 'CLM_HOSTED_ON_WORDPRESS_COM' ) ) {
			return true === constant( 'CLM_HOSTED_ON_WORDPRESS_COM' );
		}

		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return 'wordpress.com' === $host
			|| str_ends_with( $host, '.wordpress.com' )
			|| 'wpcomstaging.com' === $host
			|| str_ends_with( $host, '.wpcomstaging.com' );
	}

	/**
	 * Determine whether this request arrived over HTTPS, including an explicitly
	 * trusted TLS-terminating reverse proxy.
	 *
	 * `X-Forwarded-Proto` is attacker-controlled unless the immediate peer is a
	 * known proxy. Define `CLM_TRUSTED_PROXY_IPS` as an array of exact IPv4/IPv6
	 * addresses in wp-config.php; unconfigured, invalid, or ambiguous forwarded
	 * headers remain fail-closed.
	 *
	 * @return bool Whether application traffic is protected by TLS.
	 */
	public static function request_is_https(): bool {
		if ( is_ssl() ) {
			return true;
		}
		if ( ! defined( 'CLM_TRUSTED_PROXY_IPS' ) || ! is_array( CLM_TRUSTED_PROXY_IPS ) ) {
			return false;
		}
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? trim( $_SERVER['REMOTE_ADDR'] ) : '';
		$proto  = isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ? strtolower( trim( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) : '';
		if ( false === filter_var( $remote, FILTER_VALIDATE_IP ) || 'https' !== $proto ) {
			return false;
		}
		foreach ( CLM_TRUSTED_PROXY_IPS as $trusted ) {
			if ( is_string( $trusted ) && false !== filter_var( $trusted, FILTER_VALIDATE_IP ) && trim( $trusted ) === $remote ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve the request source without trusting caller-supplied proxy headers.
	 *
	 * The immediate peer is authoritative unless it is one of the exact proxy
	 * addresses already trusted for HTTPS detection. For a trusted proxy chain,
	 * walk X-Forwarded-For from the nearest hop and select the first untrusted
	 * address. Invalid or unreasonably large chains fall back to the immediate
	 * peer, keeping spoofed headers in one conservative bucket.
	 *
	 * @return string Canonical client IP address, or 'unknown' when unavailable.
	 */
	private static function client_ip(): string {
		$remote = self::canonical_ip( $_SERVER['REMOTE_ADDR'] ?? null );
		if ( null === $remote || ! self::trusted_proxy_ip( $remote ) ) {
			return $remote ?? 'unknown';
		}

		$forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
		if ( ! is_string( $forwarded ) || '' === trim( $forwarded ) || strlen( $forwarded ) > 1024 ) {
			return $remote;
		}
		$hops = array_map( 'trim', explode( ',', $forwarded ) );
		if ( count( $hops ) > 20 ) {
			return $remote;
		}
		for ( $index = count( $hops ) - 1; $index >= 0; --$index ) {
			$hop = self::canonical_ip( $hops[ $index ] );
			if ( null === $hop ) {
				return $remote;
			}
			if ( ! self::trusted_proxy_ip( $hop ) ) {
				return $hop;
			}
		}
		return $remote;
	}

	/**
	 * Return one normalized IPv4/IPv6 address, or null for invalid input.
	 *
	 * @param mixed $value Candidate address.
	 * @return string|null Canonical address or null.
	 */
	public static function canonical_ip( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( false === filter_var( $value, FILTER_VALIDATE_IP ) ) {
			return null;
		}
		$packed = inet_pton( $value );
		if ( false === $packed ) {
			return null;
		}
		// Treat mapped IPv4 as the exact native IPv4 source. Otherwise every
		// mapped client would collapse into the native-IPv6 ::/64 bucket.
		if ( 16 === strlen( $packed ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
			$packed = substr( $packed, 12 );
		}
		$canonical = inet_ntop( $packed );
		return false === $canonical ? null : strtolower( $canonical );
	}

	/**
	 * Return the non-identifying source granularity used by public throttles.
	 *
	 * Native IPv6 privacy addresses commonly rotate within one delegated network,
	 * so exact addresses would make the failure budget trivial to evade and allow
	 * unbounded bucket creation. A /64 prefix deliberately trades per-host
	 * precision for that resistance and can group legitimate clients sharing the
	 * same network. IPv4 and IPv4-mapped sources remain exact addresses.
	 *
	 * @return string Canonical IPv4 address, IPv6 /64 prefix, or 'unknown'.
	 */
	public static function abuse_control_source(): string {
		$source = self::client_ip();
		$packed = inet_pton( $source );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $source;
		}
		$prefix = inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) );
		return false === $prefix ? $source : strtolower( $prefix ) . '/64';
	}

	/**
	 * Whether one canonical address is an explicitly configured trusted proxy.
	 *
	 * @param string $address Canonical IPv4/IPv6 address.
	 * @return bool Whether the address is trusted.
	 */
	private static function trusted_proxy_ip( string $address ): bool {
		if ( ! defined( 'CLM_TRUSTED_PROXY_IPS' ) || ! is_array( CLM_TRUSTED_PROXY_IPS ) ) {
			return false;
		}
		foreach ( CLM_TRUSTED_PROXY_IPS as $trusted ) {
			if ( self::canonical_ip( $trusted ) === $address ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Determine whether the HTTPS exception is safe for local development.
	 *
	 * The exception requires all three controls: WordPress must report the local
	 * environment, the operator must explicitly enable the filter, and both
	 * canonical WordPress URLs must use the same exact loopback hostname.
	 *
	 * @return bool Whether insecure transport may be used locally.
	 */
	public static function insecure_local_development_allowed(): bool {
		if ( 'local' !== wp_get_environment_type()
			|| true !== apply_filters( 'clm_overseer_allow_insecure_local_development', false ) ) {
			return false;
		}

		$home_host = self::canonical_loopback_host( home_url( '/' ) );
		$site_host = self::canonical_loopback_host( site_url( '/' ) );

		return null !== $home_host && $home_host === $site_host;
	}

	/**
	 * Return an exact canonical loopback hostname from a WordPress URL.
	 *
	 * @param string $url WordPress home or site URL.
	 * @return string|null Normalized loopback hostname, or null when unsafe.
	 */
	private static function canonical_loopback_host( string $url ): ?string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return null;
		}

		$host = strtolower( $host );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$host = substr( $host, 1, -1 );
		}

		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ? $host : null;
	}

	/** Register security filters, health checks, and administrator notices. */
	public static function register(): void {
		add_filter( 'xmlrpc_enabled', array( self::class, 'xmlrpc_enabled' ) );
		// Run after Jetpack and other connectors have registered their methods so
		// nothing can reintroduce a generic method after the final allowlist.
		add_filter( 'xmlrpc_methods', array( self::class, 'xmlrpc_methods' ), PHP_INT_MAX );
		add_filter( 'pings_open', array( self::class, 'pings_open' ) );
		add_filter( 'wp_headers', array( self::class, 'wp_headers' ) );
		add_filter( 'site_status_tests', array( self::class, 'site_health_tests' ) );
		add_action( 'admin_notices', array( self::class, 'admin_notices' ) );
		add_filter( 'rest_post_dispatch', array( self::class, 'secure_rest_response' ), 20, 3 );
	}

	/**
	 * Disable authenticated XML-RPC behavior on the dedicated application.
	 *
	 * @param bool $enabled Core's current authenticated XML-RPC state.
	 * @return bool Filtered XML-RPC authentication state.
	 */
	public static function xmlrpc_enabled( bool $enabled ): bool {
		return self::xmlrpc_allowed() || self::is_jetpack_xmlrpc_request() ? $enabled : false;
	}

	/**
	 * Remove every registered XML-RPC method unless the operator opts in.
	 *
	 * WordPress may still answer the physical xmlrpc.php endpoint with a generic
	 * protocol error. Blocking that path at the web server remains recommended.
	 *
	 * @param array<string,mixed> $methods Registered XML-RPC methods.
	 * @return array<string,mixed>
	 */
	public static function xmlrpc_methods( array $methods ): array {
		if ( self::xmlrpc_allowed() ) {
			return $methods;
		}
		if ( ! self::is_jetpack_xmlrpc_request() ) {
			return array();
		}

		// Jetpack exposes only bootstrap and authorization callbacks to unsigned
		// requests, then verifies token signatures before operational callbacks.
		// Preserve only its own namespace; core publishing and pingback methods
		// remain unavailable even when an attacker appends ?for=jetpack.
		$jetpack_methods = array();
		foreach ( $methods as $method => $callback ) {
			if ( str_starts_with( $method, 'jetpack.' ) ) {
				$jetpack_methods[ $method ] = $callback;
			}
		}
		return $jetpack_methods;
	}

	/**
	 * Disable public pingbacks when the XML-RPC surface is disabled.
	 *
	 * @param bool $open Whether pings are currently open.
	 * @return bool Filtered ping state.
	 */
	public static function pings_open( bool $open ): bool {
		return self::xmlrpc_allowed() ? $open : false;
	}

	/**
	 * Remove the XML-RPC discovery header when that surface is disabled.
	 *
	 * @param array<string,string> $headers Outbound site headers.
	 * @return array<string,string> Filtered site headers.
	 */
	public static function wp_headers( array $headers ): array {
		if ( self::xmlrpc_allowed() ) {
			return $headers;
		}
		foreach ( array_keys( $headers ) as $name ) {
			if ( 'x-pingback' === strtolower( (string) $name ) ) {
				unset( $headers[ $name ] );
			}
		}
		return $headers;
	}

	/**
	 * Add CLM deployment checks to WordPress Site Health.
	 *
	 * @param array<string,mixed> $tests Registered Site Health tests.
	 * @return array<string,mixed> Site Health tests with CLM checks.
	 */
	public static function site_health_tests( array $tests ): array {
		$tests['direct']['clm_overseer_https']             = array(
			'label' => __( 'Congregation Assistant HTTPS', 'clm-overseer-suite' ),
			'test'  => array( self::class, 'test_https' ),
		);
		$tests['direct']['clm_overseer_keys']              = array(
			'label' => __( 'Congregation Assistant encryption keys', 'clm-overseer-suite' ),
			'test'  => array( self::class, 'test_keys' ),
		);
		$tests['direct']['clm_overseer_baseline']          = array(
			'label' => __( 'Congregation Assistant hosting baseline', 'clm-overseer-suite' ),
			'test'  => array( self::class, 'test_baseline' ),
		);
		$tests['direct']['clm_overseer_mail_transport']    = array(
			'label' => __( 'Congregation Assistant notification mail', 'clm-overseer-suite' ),
			'test'  => array( self::class, 'test_mail_transport' ),
		);
		$tests['direct']['clm_overseer_cron']              = array(
			'label' => __( 'Congregation Assistant scheduled jobs', 'clm-overseer-suite' ),
			'test'  => array( self::class, 'test_cron' ),
		);
		$tests['direct']['clm_overseer_push']              = array(
			'label' => __( 'Congregation Assistant push notifications', 'clm-overseer-suite' ),
			'test'  => array( self::class, 'test_push_delivery' ),
		);
		$tests['direct']['clm_overseer_database_encoding'] = array(
			'label' => __( 'Congregation Assistant database encoding', 'clm-overseer-suite' ),
			'test'  => array( self::class, 'test_database_encoding' ),
		);
		return $tests;
	}

	/**
	 * Report HTTPS transport health.
	 *
	 * @return array<string,mixed> Site Health result.
	 */
	public static function test_https(): array {
		$good = self::request_is_https();
		return self::health_result(
			$good,
			$good ? __( 'Congregation Assistant forms and console are using HTTPS', 'clm-overseer-suite' ) : __( 'HTTPS is required before Congregation Assistant can go online', 'clm-overseer-suite' ),
			$good ? __( 'Invite tokens, login cookies, and form responses are protected in transit.', 'clm-overseer-suite' ) : __( 'Configure the canonical WordPress and reverse-proxy HTTPS settings. Public invite exchange and authenticated sensitive actions remain unsafe without HTTPS.', 'clm-overseer-suite' ),
			'clm-overseer-https'
		);
	}

	/**
	 * Report dedicated encryption-key health.
	 *
	 * @return array<string,mixed> Site Health result.
	 */
	public static function test_keys(): array {
		$data_key  = self::decoded_constant_key( 'CLM_DATA_KEY' );
		$token_key = self::decoded_constant_key( 'CLM_TOKEN_KEY' );
		$data_ok   = null !== $data_key;
		$token_ok  = null !== $token_key;
		$distinct  = $data_ok && $token_ok && ! hash_equals( $data_key, $token_key );
		$good      = $data_ok && $token_ok && $distinct;
		return self::health_result(
			$good,
			$good ? __( 'Dedicated Congregation Assistant data and token keys are configured', 'clm-overseer-suite' ) : __( 'Congregation Assistant encryption/key configuration is incomplete', 'clm-overseer-suite' ),
			$good ? __( 'Keep CLM_DATA_KEY separately escrowed from database backups.', 'clm-overseer-suite' ) : __( 'Define two different random 32-byte CLM_DATA_KEY and CLM_TOKEN_KEY values outside the database. Sensitive features must fail closed until then.', 'clm-overseer-suite' ),
			'clm-overseer-keys'
		);
	}

	/**
	 * Report the conservative hosting-baseline health.
	 *
	 * @return array<string,mixed> Site Health result.
	 */
	public static function test_baseline(): array {
		$issues = array();
		if ( get_option( 'users_can_register' ) ) {
			$issues[] = __( 'public user registration is enabled', 'clm-overseer-suite' );
		}
		if ( ! defined( 'DISALLOW_FILE_EDIT' ) || true !== DISALLOW_FILE_EDIT ) {
			$issues[] = __( 'the built-in plugin/theme editor is enabled', 'clm-overseer-suite' );
		}
		if ( defined( 'WP_DEBUG_DISPLAY' ) && true === WP_DEBUG_DISPLAY ) {
			$issues[] = __( 'debug errors may be displayed to visitors', 'clm-overseer-suite' );
		}
		if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
			/* translators: %s: currently running PHP version. */
			$issues[] = sprintf( __( 'PHP %s is below the recommended PHP 8.3 baseline', 'clm-overseer-suite' ), PHP_VERSION );
		}
		$good = array() === $issues;
		return self::health_result(
			$good,
			$good ? __( 'The Congregation Assistant hosting baseline is hardened', 'clm-overseer-suite' ) : __( 'The Congregation Assistant hosting baseline needs attention', 'clm-overseer-suite' ),
			$good ? __( 'Continue to require MFA, minimal plugins/themes, encrypted backups, and a real cron trigger.', 'clm-overseer-suite' ) : implode( '; ', $issues ) . '.',
			'clm-overseer-baseline'
		);
	}

	/**
	 * Report the mail integration, configuration, and enablement state.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_mail_transport(): array {
		$available = Jobs::wp_mail_smtp_available();
		$ready     = $available && Jobs::wp_mail_smtp_ready();
		$enabled   = $ready && Jobs::any_notifications_enabled();
		if ( ! $available ) {
			$label       = __( 'WP Mail SMTP is required for Congregation Assistant reminders', 'clm-overseer-suite' );
			$status      = 'critical';
			$description = __( 'Congregation Assistant has paused email notifications so they cannot fall back to unmanaged PHP mail. Install and activate a current WP Mail SMTP release, then configure and test it.', 'clm-overseer-suite' );
		} elseif ( ! $ready ) {
			$label       = __( 'WP Mail SMTP setup is incomplete for Congregation Assistant reminders', 'clm-overseer-suite' );
			$status      = 'critical';
			$description = __( 'Congregation Assistant has paused email notifications. Select and completely configure a non-default WP Mail SMTP mailer, clear the Do Not Send setting, and complete an Email Test.', 'clm-overseer-suite' );
		} elseif ( ! $enabled ) {
			$label       = __( 'Congregation Assistant email notifications are not enabled', 'clm-overseer-suite' );
			$status      = 'recommended';
			$description = __( 'WP Mail SMTP is ready, but automated email remains off by default. After inbox receipt is verified and legacy reminder jobs are disabled, a security overseer can enable the approved notifications in Congregation Assistant settings.', 'clm-overseer-suite' );
		} else {
			$label       = __( 'WP Mail SMTP is ready for Congregation Assistant reminders', 'clm-overseer-suite' );
			$status      = 'good';
			$description = __( 'On the required dedicated site without a conflicting mail plugin, Congregation Assistant hands reminders to a complete, non-default WP Mail SMTP mailer. Continue to monitor provider delivery; this check cannot prove inbox receipt.', 'clm-overseer-suite' );
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Performance', 'clm-overseer-suite' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '',
			'test'        => 'clm-overseer-mail-transport',
		);
	}

	/**
	 * Report whether recurring CLM jobs are present and executing successfully.
	 *
	 * @return array<string,mixed> Site Health result.
	 */
	public static function test_cron(): array {
		$issue = Jobs::cron_health_issue();
		if ( null === $issue ) {
			return self::health_result(
				true,
				__( 'Congregation Assistant scheduled jobs are running', 'clm-overseer-suite' ),
				__( 'The hourly reminder/session job and daily retention job are scheduled and have completed recently. Continue to invoke wp-cron.php from a real system scheduler.', 'clm-overseer-suite' ),
				'clm-overseer-cron'
			);
		}

		if ( 'missing' === $issue ) {
			$label       = __( 'Congregation Assistant scheduled jobs are missing', 'clm-overseer-suite' );
			$description = __( 'Congregation Assistant could not register its hourly and daily WordPress cron events. Reminders and retention work are paused until cron storage is repaired and the events are restored.', 'clm-overseer-suite' );
		} elseif ( str_ends_with( $issue, '_failed' ) ) {
			$label       = __( 'A Congregation Assistant scheduled task failed', 'clm-overseer-suite' );
			$description = __( 'A privacy-safe execution record reports that part of the most recent maintenance cycle failed. Independent later cleanup tasks were still attempted. Review private server diagnostics, repair the failing service, and verify the next cycle succeeds.', 'clm-overseer-suite' );
		} else {
			$label       = __( 'Congregation Assistant scheduled jobs are stale', 'clm-overseer-suite' );
			$description = __( 'The cron events exist, but recent successful execution cannot be verified. Repair the real cron trigger and database option storage, then run both Congregation Assistant jobs and confirm Site Health recovers.', 'clm-overseer-suite' );
		}

		return self::health_result(
			false,
			$label,
			$description,
			'clm-overseer-cron'
		);
	}

	/**
	 * Report how many push notices the push services took in the last days.
	 *
	 * Totals only: no device, person, kind of notice or text is counted or shown.
	 * A refused notice is never tried again, so it is not among those given up:
	 * more failures than accepted notices is a problem too.
	 *
	 * @return array<string,mixed> Site Health result.
	 */
	public static function test_push_delivery(): array {
		$stats   = Web_Push::delivery_stats();
		$healthy = $stats['lost'] * 20 <= $stats['sent'] && $stats['failed'] <= $stats['sent'];
		$counts  = sprintf(
			/* translators: 1: notices accepted, 2: failed tries, 3: notices given up, 4: devices removed. */
			__( 'In the last days with notices, push services accepted %1$d, %2$d tries failed, %3$d message or inbox notices were given up after three tries, and %4$d devices that no longer accept notices were removed. An accepted notice can still be held back by the phone.', 'clm-overseer-suite' ),
			$stats['sent'],
			$stats['failed'],
			$stats['lost'],
			$stats['removed']
		);
		$label            = 0 === $stats['sent']
			? __( 'Congregation Assistant has sent no push notifications lately', 'clm-overseer-suite' )
			: __( 'Congregation Assistant push notifications are being accepted', 'clm-overseer-suite' );
		$result           = self::health_result(
			$healthy,
			$healthy ? $label : __( 'Some Congregation Assistant push notifications could not be sent', 'clm-overseer-suite' ),
			$counts,
			'clm-overseer-push'
		);
		$result['status'] = $healthy ? 'good' : 'recommended';
		$result['badge']  = array(
			'label' => __( 'Performance', 'clm-overseer-suite' ),
			'color' => 'blue',
		);
		return $result;
	}

	/**
	 * Warn when the active connection or WordPress tables are not utf8mb4.
	 *
	 * This check is deliberately read-only. Existing text may require a
	 * backup-tested byte-preserving migration, so this plugin must never
	 * attempt a blind character-set conversion.
	 *
	 * @return array<string,mixed> Site Health result.
	 */
	public static function test_database_encoding(): array {
		$state = self::database_encoding_state();
		if ( 'good' === $state ) {
			return self::health_result(
				true,
				__( 'The WordPress database connection and tables use utf8mb4', 'clm-overseer-suite' ),
				__( 'The active connection and all tables under the WordPress database prefix report utf8mb4 metadata.', 'clm-overseer-suite' ),
				'clm-overseer-database-encoding'
			);
		}
		if ( 'unsafe' === $state ) {
			return self::health_result(
				false,
				__( 'The WordPress database encoding needs attention', 'clm-overseer-suite' ),
				__( 'The active connection or one or more WordPress tables are not using utf8mb4. Take a verified backup and plan a host-assisted, byte-preserving migration; do not run a blind table conversion because existing text may be double-encoded.', 'clm-overseer-suite' ),
				'clm-overseer-database-encoding'
			);
		}

		return array(
			'label'       => __( 'The WordPress database encoding could not be verified', 'clm-overseer-suite' ),
			'status'      => 'recommended',
			'badge'       => array(
				'label' => __( 'Security', 'clm-overseer-suite' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Site Health could not read the active connection or table-collation metadata. Ask the host to confirm that the WordPress connection and every WordPress table use utf8mb4.', 'clm-overseer-suite' ) . '</p>',
			'actions'     => '',
			'test'        => 'clm-overseer-database-encoding',
		);
	}

	/** Return good, unsafe, or unavailable for the read-only encoding check. */
	private static function database_encoding_state(): string {
		global $wpdb;
		try {
			Db::clear_error();
			$connection_charset   = $wpdb->get_var( 'SELECT @@character_set_connection' );
			$connection_collation = $wpdb->get_var( 'SELECT @@collation_connection' );
			$base_prefix          = isset( $wpdb->base_prefix ) && is_string( $wpdb->base_prefix )
				? $wpdb->base_prefix
				: (string) $wpdb->prefix;
			$non_utf8_tables      = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*)
					 FROM information_schema.TABLES
					 WHERE TABLE_SCHEMA = DATABASE()
					   AND TABLE_TYPE = 'BASE TABLE'
					   AND TABLE_NAME LIKE %s
					   AND (TABLE_COLLATION IS NULL OR TABLE_COLLATION NOT LIKE %s)",
					$wpdb->esc_like( $base_prefix ) . '%',
					'utf8mb4%'
				)
			);
		} catch ( \Throwable ) {
			return 'unavailable';
		}

		if (
			! is_string( $connection_charset )
			|| ! is_string( $connection_collation )
			|| ! is_numeric( $non_utf8_tables )
			|| ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error )
		) {
			return 'unavailable';
		}

		$connection_utf8 = 'utf8mb4' === strtolower( $connection_charset )
			&& str_starts_with( strtolower( $connection_collation ), 'utf8mb4_' );
		return $connection_utf8 && 0 === (int) $non_utf8_tables ? 'good' : 'unsafe';
	}

	/** Show setup problems only to relevant security or public-talk managers. */
	public static function admin_notices(): void {
		$can_manage_setup   = current_user_can( 'clm_manage_security' ) || current_user_can( 'clm_manage_settings' ) || current_user_can( 'clm_manage_access' );
		$can_manage_talks   = current_user_can( 'clm_manage_public_talks' );
		$can_manage_support = current_user_can( 'clm_manage_support_roster' );
		if ( ! $can_manage_setup && ! $can_manage_talks && ! $can_manage_support ) {
			return;
		}
		$messages = array();
		if ( $can_manage_setup ) {
			if ( ! self::request_is_https() ) {
				$messages[] = __( 'HTTPS is not detected. Do not issue Congregation Assistant public invitations until the site and any reverse proxy report HTTPS correctly.', 'clm-overseer-suite' );
			}
			if ( ! self::constant_has_32_bytes( 'CLM_DATA_KEY' ) || ! self::constant_has_32_bytes( 'CLM_TOKEN_KEY' ) ) {
				$messages[] = __( 'CLM_DATA_KEY and CLM_TOKEN_KEY must be configured as separate 32-byte secrets outside the database. Sensitive modules are locked without them.', 'clm-overseer-suite' );
			}
			if ( null !== Jobs::cron_health_issue() ) {
				$messages[] = __( 'The Congregation Assistant scheduled jobs are missing, stale, or failed. Review Site Health, repair the real scheduler or failing cleanup service, and verify a successful cycle before relying on reminders or retention.', 'clm-overseer-suite' );
			}
		}
		if ( array() !== $messages ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Congregation Assistant security setup is incomplete.', 'clm-overseer-suite' ) . '</strong></p><ul>';
			foreach ( $messages as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></div>';
		}

		// Reminders are an optional module. Keep its transport health visible in
		// Site Health and Settings, but do not interrupt unrelated administration
		// while the operator has deliberately left reminders disabled.
		if ( ! Jobs::any_notifications_enabled() ) {
			return;
		}

		if ( ! Jobs::wp_mail_smtp_available() ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Congregation Assistant email notifications are paused.', 'clm-overseer-suite' ) . '</strong> ';
			echo esc_html__( 'Install and activate a current WP Mail SMTP release. Congregation Assistant will not fall back to unmanaged PHP mail.', 'clm-overseer-suite' );
			echo '</p></div>';
		} elseif ( ! Jobs::wp_mail_smtp_ready() ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Congregation Assistant email notifications are paused.', 'clm-overseer-suite' ) . '</strong> ';
			echo esc_html__( 'Completely configure a non-default WP Mail SMTP mailer, clear Do Not Send, and verify a successful Email Test with inbox receipt.', 'clm-overseer-suite' );
			echo '</p></div>';
		}
	}

	/**
	 * Add private, non-indexable headers to CLM REST responses.
	 *
	 * @param mixed            $response REST response before filtering.
	 * @param \WP_REST_Server  $server   Active REST server.
	 * @param \WP_REST_Request $request  Current REST request.
	 * @return mixed Filtered response.
	 */
	public static function secure_rest_response( $response, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
		$route = $request->get_route();
		if ( ( ! str_starts_with( $route, '/clm/v1/' ) && ! str_starts_with( $route, '/clm-mobile/v1/' ) ) || ! $response instanceof \WP_HTTP_Response ) {
			return $response;
		}
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
		return $response;
	}

	/**
	 * Build a consistent security Site Health result.
	 *
	 * @param bool   $good        Whether the check passed.
	 * @param string $label       Human-readable result label.
	 * @param string $description Human-readable result explanation.
	 * @param string $test        Stable Site Health test identifier.
	 * @return array<string,mixed> Site Health result.
	 */
	private static function health_result( bool $good, string $label, string $description, string $test ): array {
		return array(
			'label'       => $label,
			'status'      => $good ? 'good' : 'critical',
			'badge'       => array(
				'label' => __( 'Security', 'clm-overseer-suite' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '',
			'test'        => $test,
		);
	}

	/**
	 * Check whether a named key constant decodes to exactly 32 bytes.
	 *
	 * @param string $name Constant name.
	 * @return bool Whether the configured key is valid.
	 */
	private static function constant_has_32_bytes( string $name ): bool {
		return null !== self::decoded_constant_key( $name );
	}

	/**
	 * Decode a configured key without exposing parsing errors to Site Health.
	 *
	 * @param string $name Constant name.
	 * @return string|null Raw key material, or null when unavailable.
	 */
	private static function decoded_constant_key( string $name ): ?string {
		try {
			return Crypto::configured_key( $name );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/**
	 * Detect Jetpack's dedicated XML-RPC transport route.
	 *
	 * This routing flag grants no authority by itself. Jetpack limits unsigned
	 * requests to bootstrap and authorization callbacks, verifies signatures
	 * for operational calls, and xmlrpc_methods() restricts the namespace to
	 * `jetpack.*`.
	 */
	private static function is_jetpack_xmlrpc_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact read-only routing comparison; Jetpack performs request authentication.
		return isset( $_GET['for'] ) && is_string( $_GET['for'] ) && 'jetpack' === $_GET['for'];
	}

	/**
	 * Return whether an operator explicitly opted into the XML-RPC surface.
	 *
	 * @return bool Whether XML-RPC methods, pings, and discovery are allowed.
	 */
	private static function xmlrpc_allowed(): bool {
		return true === apply_filters( 'clm_overseer_allow_xmlrpc', false );
	}
}
