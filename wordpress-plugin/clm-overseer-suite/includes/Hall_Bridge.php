<?php
/**
 * Shared Kingdom Hall bridge (clm-hall-bridge/v1).
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Hall_Duties;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Signed, zero-PII server-to-server bridge between congregations sharing one
 * Kingdom Hall (WordPress <-> Spacefast, Spacefast <-> Spacefast, WP <-> WP).
 *
 * Wire contract: docs/HALL-BRIDGE-V1.md (clm-hall-bridge/v1).
 * Publisher names, group rosters, helper requests, and internal participant IDs
 * never cross the bridge.
 */
final class Hall_Bridge {
	public const PROTOCOL           = 'clm-hall-bridge/v1';
	public const VERSION            = 1;
	public const SIGNATURE_PREFIX   = 'CLM-HALL-BRIDGE-V1';
	public const TIMESTAMP_SKEW_SEC = 300;
	public const REST_NAMESPACE     = 'clm-hall-bridge/v1';

	/** Settings keys (encrypted at rest via Crypto::encrypt). */
	public const PEERS_SETTING_KEY   = 'hallBridgePeers';
	public const PAIRING_SETTING_KEY = 'hallBridgePairing';
	private const SECRET_PURPOSE     = 'setting.private';

	/** Option key prefix for atomic replay-protection nonce records. */
	private const NONCE_OPTION_PREFIX = 'clm_br_n_';

	/** Option key storing the atomic lease lock for peer/pairing store mutations. */
	private const LOCK_OPTION_NAME = 'clm_hall_bridge_lock';

	/** Option key tracking the last bounded expired-nonce sweep timestamp. */
	private const NONCE_SWEEP_OPTION = 'clm_hall_bridge_nonce_sweep_at';

	/** Minimum seconds between automatic expired-nonce sweeps. */
	private const NONCE_SWEEP_INTERVAL_SEC = 3600;

	private const PEER_ID_PATTERN   = '/^[a-z0-9][a-z0-9_-]{1,62}$/D';
	private const BRIDGE_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{2,63}$/D';
	private const HEX_SHA256        = '/^[0-9a-fA-F]{64}$/D';
	private const TS_SEC_PATTERN    = '/^\d{9,12}$/D';

	/**
	 * Validate a peer slug (e.g. "riverside", "lakeside-south").
	 *
	 * @param string $value Candidate peer slug.
	 */
	public static function is_valid_peer_id( string $value ): bool {
		return 1 === preg_match( self::PEER_ID_PATTERN, $value );
	}

	/**
	 * Validate a bridge card/assignment/hall identifier.
	 *
	 * @param string $value Candidate bridge identifier.
	 */
	public static function is_valid_bridge_id( string $value ): bool {
		return 1 === preg_match( self::BRIDGE_ID_PATTERN, $value );
	}

	/**
	 * Validate a checklist item status.
	 *
	 * @param string $value Candidate status string.
	 */
	public static function is_valid_checklist_status( string $value ): bool {
		return '' === $value || 'done' === $value || 'na' === $value;
	}

	/**
	 * Derive the canonical REST route pathname including any subfolder install prefix.
	 *
	 * Matches the platform client's extractBridgePath() behavior so HMAC-SHA256
	 * signing works identically for root installs and WordPress installs in a
	 * subdirectory (e.g. /sub/wp-json/clm-hall-bridge/v1/sync/push).
	 * Any query string or fragment suffix on `$sub_path` is stripped so the
	 * returned value is always a pure pathname.
	 *
	 * @param string $sub_path Route path relative to the namespace (e.g. "/sync/push").
	 */
	public static function canonical_route_path( string $sub_path ): string {
		$parsed = wp_parse_url( rest_url( self::REST_NAMESPACE ), PHP_URL_PATH );
		$base   = is_string( $parsed ) && '' !== trim( $parsed ) ? trim( $parsed ) : '/wp-json/' . self::REST_NAMESPACE;
		$base   = '/' . ltrim( rtrim( $base, '/' ), '/' );
		$sub    = trim( $sub_path );
		$sub    = trim( substr( $sub, 0, strcspn( $sub, '?#' ) ) );
		if ( '' === $sub || '/' === $sub ) {
			return $base;
		}
		return $base . '/' . ltrim( $sub, '/' );
	}

	/**
	 * Validate an outbound partner URL: public https:// host on port 443 only.
	 *
	 * Rejects non-HTTPS schemes, explicit non-443 ports, embedded credentials,
	 * localhost (including trailing-dot forms), non-canonical IPv4 literals,
	 * IPv4-mapped/compatible IPv6 targeting non-public IPv4, RFC 6598 CGNAT,
	 * 0.0.0.0/8, and private/reserved IPv4 or IPv6 addresses.
	 *
	 * @param string $url Candidate outbound URL.
	 */
	public static function is_valid_outbound_https_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return false;
		}
		$host = strtolower( trim( (string) $parts['host'] ) );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$host = substr( $host, 1, -1 );
		}
		$host = rtrim( $host, '.' );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return false;
		}
		// Reject alternate numeric, hex, octal, or short IPv4 hostname encodings.
		if ( 1 === preg_match( '/^(?:0x[0-9a-f]+|\d+)(?:\.(?:0x[0-9a-f]+|\d+)){0,3}$/', $host ) ) {
			if ( ! self::is_canonical_ipv4( $host ) ) {
				return false;
			}
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			if ( ! self::is_public_ipv4( $host ) ) {
				return false;
			}
		} elseif ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return false;
			}
			$packed = @inet_pton( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Input already validated as IPv6.
			if ( ! is_string( $packed ) || 16 !== strlen( $packed ) ) {
				return false;
			}
			$is_v4_mapped     = ( str_repeat( "\x00", 10 ) . "\xff\xff" ) === substr( $packed, 0, 12 );
			$is_v4_compatible = str_repeat( "\x00", 12 ) === substr( $packed, 0, 12 );
			if ( $is_v4_mapped || $is_v4_compatible ) {
				$embedded_v4 = inet_ntop( substr( $packed, 12, 4 ) );
				if ( ! is_string( $embedded_v4 ) || ! self::is_public_ipv4( $embedded_v4 ) ) {
					return false;
				}
			}
		}
		return false !== wp_http_validate_url( $url );
	}

	/**
	 * Verify a string is a canonical 4-octet decimal IPv4 address without leading zeros.
	 *
	 * @param string $host Candidate hostname.
	 */
	private static function is_canonical_ipv4( string $host ): bool {
		$octets = explode( '.', $host );
		if ( 4 !== count( $octets ) ) {
			return false;
		}
		foreach ( $octets as $octet ) {
			if ( 1 !== preg_match( '/^(?:0|[1-9]\d{0,2})$/', $octet ) || (int) $octet > 255 ) {
				return false;
			}
		}
		return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
	}

	/**
	 * Verify an IPv4 address is globally routable (not private, reserved, loopback, link-local, 0.0.0.0/8, or CGNAT).
	 *
	 * @param string $ip Canonical IPv4 address string.
	 */
	private static function is_public_ipv4( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		$long = ip2long( $ip );
		if ( false === $long ) {
			return false;
		}
		$unsigned = $long & 0xFFFFFFFF;
		// Explicitly block 0.0.0.0/8 ("this network") and RFC 6598 CGNAT (100.64.0.0/10).
		if ( 0 === ( $unsigned & 0xFF000000 ) || 0x64400000 === ( $unsigned & 0xFFC00000 ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Build the deterministic path + sorted RFC 3986 query string for signing.
	 *
	 * @param string              $route_path   Path starting with / (e.g. /clm-hall-bridge/v1/changes).
	 * @param array<string,mixed> $query_params Query parameters map.
	 */
	public static function build_path_and_query( string $route_path, array $query_params ): string {
		$pairs = array();
		foreach ( $query_params as $key => $value ) {
			$k = (string) $key;
			if ( '' === $k || is_array( $value ) || is_object( $value ) ) {
				continue;
			}
			$pairs[] = array( $k, (string) $value );
		}
		if ( array() === $pairs ) {
			return $route_path;
		}
		usort(
			$pairs,
			static function ( array $a, array $b ): int {
				$cmp = strcmp( $a[0], $b[0] );
				return 0 !== $cmp ? $cmp : strcmp( $a[1], $b[1] );
			}
		);
		$parts = array();
		foreach ( $pairs as $pair ) {
			$parts[] = rawurlencode( $pair[0] ) . '=' . rawurlencode( $pair[1] );
		}
		return $route_path . '?' . implode( '&', $parts );
	}

	/**
	 * Build the canonical LF-separated signing string.
	 *
	 * @param string $method         HTTP method.
	 * @param string $path_and_query Canonical path and sorted query string.
	 * @param string $timestamp      Unix seconds timestamp string.
	 * @param string $nonce          Request nonce.
	 * @param string $raw_body       Raw HTTP request body bytes.
	 */
	public static function canonical_request(
		string $method,
		string $path_and_query,
		string $timestamp,
		string $nonce,
		string $raw_body
	): string {
		$body_hash = hash( 'sha256', $raw_body );
		return implode(
			"\n",
			array(
				self::SIGNATURE_PREFIX,
				strtoupper( $method ),
				$path_and_query,
				$timestamp,
				$nonce,
				$body_hash,
			)
		);
	}

	/**
	 * Sign a canonical bridge request with HMAC-SHA256 (lowercase hex).
	 *
	 * @param string $secret         Shared peer secret.
	 * @param string $method         HTTP method.
	 * @param string $path_and_query Canonical path and sorted query string.
	 * @param string $timestamp      Unix seconds timestamp string.
	 * @param string $nonce          Request nonce.
	 * @param string $raw_body       Raw HTTP request body bytes.
	 */
	public static function sign_request(
		string $secret,
		string $method,
		string $path_and_query,
		string $timestamp,
		string $nonce,
		string $raw_body
	): string {
		return hash_hmac(
			'sha256',
			self::canonical_request( $method, $path_and_query, $timestamp, $nonce, $raw_body ),
			$secret
		);
	}

	/**
	 * Constant-time verification of a CLM-HALL-BRIDGE-V1 HMAC-SHA256 signature.
	 *
	 * @param string $secret         Shared peer secret.
	 * @param string $method         HTTP method.
	 * @param string $path_and_query Canonical path and sorted query string.
	 * @param string $timestamp      Unix seconds timestamp string.
	 * @param string $nonce          Request nonce.
	 * @param string $raw_body       Raw HTTP request body bytes.
	 * @param string $signature_hex  Hex-encoded signature header value.
	 */
	public static function verify_signature(
		string $secret,
		string $method,
		string $path_and_query,
		string $timestamp,
		string $nonce,
		string $raw_body,
		string $signature_hex
	): bool {
		if ( 1 !== preg_match( self::HEX_SHA256, $signature_hex ) ) {
			return false;
		}
		$expected = self::sign_request( $secret, $method, $path_and_query, $timestamp, $nonce, $raw_body );
		return hash_equals( strtolower( $expected ), strtolower( $signature_hex ) );
	}

	/**
	 * Verify Unix-seconds timestamp is within ±TIMESTAMP_SKEW_SEC.
	 *
	 * @param string   $timestamp Unix seconds timestamp string.
	 * @param int|null $now_sec   Optional current Unix timestamp for testing.
	 */
	public static function is_timestamp_fresh( string $timestamp, ?int $now_sec = null ): bool {
		if ( 1 !== preg_match( self::TS_SEC_PATTERN, $timestamp ) ) {
			return false;
		}
		$parsed = (int) $timestamp;
		if ( $parsed <= 0 ) {
			return false;
		}
		$current = $now_sec ?? time();
		return abs( $current - $parsed ) <= self::TIMESTAMP_SKEW_SEC;
	}

	/**
	 * Strip every field except `{status, updatedAt}` so publisher IDs never
	 * cross the bridge.
	 *
	 * @param mixed $raw Decoded checklistState map.
	 * @return array<string,array{status:string,updatedAt:string}>
	 */
	public static function sanitize_checklist_state( mixed $raw ): array {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $item_id => $entry ) {
			$key = trim( (string) $item_id );
			if ( '' === $key || strlen( $key ) > 64 || ! is_array( $entry ) ) {
				continue;
			}
			$status     = isset( $entry['status'] ) && is_string( $entry['status'] ) ? trim( $entry['status'] ) : '';
			$updated_at = isset( $entry['updatedAt'] ) && is_string( $entry['updatedAt'] ) ? trim( $entry['updatedAt'] ) : '';
			if ( ! self::is_valid_checklist_status( $status ) || '' === $updated_at || strlen( $updated_at ) > 40 ) {
				continue;
			}
			$out[ $key ] = array(
				'status'    => $status,
				'updatedAt' => $updated_at,
			);
		}
		return $out;
	}

	/**
	 * Deterministic per-item checklist merge: newer ISO-8601 updatedAt wins;
	 * ties break by status rank (done > na > "").
	 *
	 * @param array<string,array{status:string,updatedAt:string}> $existing Existing sanitized state.
	 * @param string                                              $item_id  Checklist item identifier.
	 * @param string                                              $status   New status.
	 * @param string                                              $updated_at ISO-8601 timestamp.
	 * @return array{state:array<string,array{status:string,updatedAt:string}>,changed:bool}
	 */
	public static function merge_checklist_item(
		array $existing,
		string $item_id,
		string $status,
		string $updated_at
	): array {
		$next    = $existing;
		$current = $next[ $item_id ] ?? null;
		if ( is_array( $current ) ) {
			if ( $current['updatedAt'] > $updated_at ) {
				return array(
					'state'   => $next,
					'changed' => false,
				);
			}
			if (
				$current['updatedAt'] === $updated_at
				&& self::status_rank( $current['status'] ) >= self::status_rank( $status )
			) {
				return array(
					'state'   => $next,
					'changed' => false,
				);
			}
		}
		$next[ $item_id ] = array(
			'status'    => $status,
			'updatedAt' => $updated_at,
		);
		return array(
			'state'   => $next,
			'changed' => true,
		);
	}

	/**
	 * Merge an incoming sanitized checklistState map into an existing one.
	 *
	 * @param array<string,array{status:string,updatedAt:string}> $existing Existing state.
	 * @param array<string,array{status:string,updatedAt:string}> $incoming Incoming state.
	 * @return array<string,array{status:string,updatedAt:string}>
	 */
	public static function merge_checklist_states( array $existing, array $incoming ): array {
		$merged = $existing;
		foreach ( $incoming as $item_id => $entry ) {
			$result = self::merge_checklist_item( $merged, (string) $item_id, $entry['status'], $entry['updatedAt'] );
			$merged = $result['state'];
		}
		return $merged;
	}

	/**
	 * Deterministic tie-break rank for checklist item statuses.
	 *
	 * @param string $status Checklist item status.
	 */
	private static function status_rank( string $status ): int {
		if ( 'done' === $status ) {
			return 3;
		}
		if ( 'na' === $status ) {
			return 2;
		}
		return 1;
	}

	/**
	 * Authenticate an incoming signed bridge REST request (fail closed).
	 *
	 * @param \WP_REST_Request $request    REST request.
	 * @param string           $route_path Canonical route path.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 * @return array{ok:bool,peer?:array<string,mixed>,error?:\WP_REST_Response}
	 */
	public static function authenticate_request( \WP_REST_Request $request, string $route_path ): array {
		if ( ! Crypto::is_configured() ) {
			return array(
				'ok'    => false,
				'error' => self::error_response( 503, 'clm_bridge_unavailable', 'Bridge keys are not configured.' ),
			);
		}

		$version   = trim( (string) $request->get_header( 'x-clm-bridge-version' ) );
		$peer_id   = trim( (string) $request->get_header( 'x-clm-bridge-peer' ) );
		$timestamp = trim( (string) $request->get_header( 'x-clm-bridge-timestamp' ) );
		$nonce     = trim( (string) $request->get_header( 'x-clm-bridge-nonce' ) );
		$signature = trim( (string) $request->get_header( 'x-clm-bridge-signature' ) );

		if (
			(string) self::VERSION !== $version
			|| ! self::is_valid_peer_id( $peer_id )
			|| strlen( $nonce ) < 16
			|| strlen( $nonce ) > 128
			|| '' === $signature
			|| ! self::is_timestamp_fresh( $timestamp )
		) {
			return array(
				'ok'    => false,
				'error' => self::error_response( 401, 'clm_bridge_auth_failed', 'Unauthorized bridge request.' ),
			);
		}

		try {
			$peers = self::load_peers();
		} catch ( \RuntimeException ) {
			return array(
				'ok'    => false,
				'error' => self::error_response( 503, 'clm_bridge_unavailable', 'Bridge peer store could not be read.' ),
			);
		}

		$peer = $peers[ $peer_id ] ?? null;
		if ( ! is_array( $peer ) || ! empty( $peer['revokedAt'] ) || empty( $peer['secret'] ) ) {
			return array(
				'ok'    => false,
				'error' => self::error_response( 401, 'clm_bridge_auth_failed', 'Unauthorized bridge request.' ),
			);
		}

		$path_and_query = self::build_path_and_query( $route_path, $request->get_query_params() );
		$raw_body       = (string) $request->get_body();
		if ( ! self::verify_signature( (string) $peer['secret'], $request->get_method(), $path_and_query, $timestamp, $nonce, $raw_body, $signature ) ) {
			return array(
				'ok'    => false,
				'error' => self::error_response( 401, 'clm_bridge_auth_failed', 'Unauthorized bridge request.' ),
			);
		}

		$nonce_key  = self::NONCE_OPTION_PREFIX . substr( hash( 'sha256', $peer_id . "\0" . $nonce ), 0, 32 );
		$now_sec    = time();
		$expires_at = (string) ( $now_sec + ( self::TIMESTAMP_SKEW_SEC * 2 ) );
		$claimed    = add_option( $nonce_key, $expires_at, '', false );
		if ( ! $claimed && (int) get_option( $nonce_key, 0 ) <= $now_sec ) {
			delete_option( $nonce_key );
			$claimed = add_option( $nonce_key, $expires_at, '', false );
		}
		if ( ! $claimed ) {
			return array(
				'ok'    => false,
				'error' => self::error_response( 401, 'clm_bridge_auth_failed', 'Unauthorized bridge request.' ),
			);
		}

		$last_sweep = (int) get_option( self::NONCE_SWEEP_OPTION, 0 );
		if ( ( $now_sec - $last_sweep ) >= self::NONCE_SWEEP_INTERVAL_SEC ) {
			update_option( self::NONCE_SWEEP_OPTION, (string) $now_sec, false );
			self::sweep_expired_nonces( $now_sec );
		}

		return array(
			'ok'   => true,
			'peer' => $peer,
		);
	}

	/**
	 * Delete expired replay-protection nonce options in a single bounded query.
	 *
	 * @param int|null $now_sec Optional current Unix timestamp for testing.
	 * @param int      $limit   Maximum number of expired rows to delete per call.
	 * @return int Number of deleted rows.
	 */
	public static function sweep_expired_nonces( ?int $now_sec = null, int $limit = 100 ): int {
		global $wpdb;
		if (
			! isset( $wpdb )
			|| ! is_object( $wpdb )
			|| ! isset( $wpdb->options )
			|| ! method_exists( $wpdb, 'query' )
			|| ! method_exists( $wpdb, 'prepare' )
			|| ! method_exists( $wpdb, 'esc_like' )
		) {
			return 0;
		}
		$now   = $now_sec ?? time();
		$limit = max( 1, min( 500, $limit ) );
		$like  = $wpdb->esc_like( self::NONCE_OPTION_PREFIX ) . '%';
		try {
			$deleted = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) <= %d LIMIT %d',
					$wpdb->options,
					$like,
					$now,
					$limit
				)
			);
			return is_int( $deleted ) ? $deleted : 0;
		} catch ( \Throwable ) {
			return 0;
		}
	}

	/**
	 * Build a PII-free snapshot of hall duties (and optional maintenance data
	 * supplied by Maintenance filters once PR #749 merges).
	 *
	 * Cleared/unassigned weeks are emitted as tombstone entries with
	 * `holderPeerId => null` so receivers know a previously assigned duty was
	 * cleared. Note: the read-only `congregation-assistant-platform` receiver's
	 * `applyBridgeBatchToDb` currently skips empty/null `holderPeerId`, so
	 * cross-repo tombstone propagation also requires a future platform update.
	 *
	 * Congregation mapping prefers the stable integer `congregationId` stored
	 * on peer records over display-name matching. Exact normalized name
	 * matching is only used as a fallback for peers without a `congregationId`.
	 * Unmatched congregations emit `null` instead of a phantom slugified peer ID.
	 *
	 * @param array<string,mixed> $peer  Authenticated peer record.
	 * @param string|null         $since Optional ISO-8601 watermark for incremental changes.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the stored peers map cannot be read safely.
	 */
	public static function build_snapshot( array $peer, ?string $since = null ): array {
		$plan          = Hall_Duties::plan( null, Hall_Duties::DEFAULT_WEEKS );
		$host_name     = Congregation_Profile::congregation_name();
		$host_peer_id  = (string) ( $peer['hostPeerId'] ?? self::slugify_peer_id( $host_name ) );
		$hall_uid      = (string) ( $peer['hallUid'] ?? ( 'hall_' . $host_peer_id ) );
		$all_peers     = self::load_peers();
		$id_to_peer    = array();
		$name_to_peer  = array( strtolower( trim( $host_name ) ) => $host_peer_id );
		$peers_payload = array(
			array(
				'peerId'   => $host_peer_id,
				'name'     => $host_name,
				'role'     => 'host',
				'platform' => 'wordpress',
			),
		);
		foreach ( $all_peers as $pid => $p ) {
			if ( ! is_array( $p ) || ! empty( $p['revokedAt'] ) ) {
				continue;
			}
			$peer_id_str = (string) $pid;
			$pname       = (string) ( $p['name'] ?? $peer_id_str );
			if ( isset( $p['congregationId'] ) && is_int( $p['congregationId'] ) && $p['congregationId'] >= 1 ) {
				$id_to_peer[ $p['congregationId'] ] = $peer_id_str;
			}
			$name_to_peer[ strtolower( trim( $pname ) ) ] = $peer_id_str;
			$peers_payload[]                              = array(
				'peerId'   => $peer_id_str,
				'name'     => $pname,
				'role'     => (string) ( $p['role'] ?? 'partner' ),
				'platform' => (string) ( $p['platform'] ?? 'spacefast' ),
			);
		}

		$now_iso     = self::now_iso();
		$weeks       = $plan['weeks'];
		$from_week   = isset( $weeks[0]['weekStart'] ) ? (string) $weeks[0]['weekStart'] : '';
		$last_index  = count( $weeks ) - 1;
		$to_week     = $last_index >= 0 && isset( $weeks[ $last_index ]['weekStart'] ) ? (string) $weeks[ $last_index ]['weekStart'] : '';
		$updated_map = '' !== $from_week && '' !== $to_week ? self::duty_updated_at_map( $from_week, $to_week ) : array();
		$duties      = array();
		foreach ( $weeks as $week ) {
			$week_start = (string) $week['weekStart'];
			foreach ( Hall_Duties::DUTIES as $duty ) {
				$assignee    = $week[ $duty ] ?? null;
				$updated_at  = $updated_map[ $week_start . ':' . $duty ] ?? $now_iso;
				$holder_peer = null;
				if ( is_array( $assignee ) ) {
					if ( empty( $assignee['shared'] ) ) {
						$holder_peer = $host_peer_id;
					} else {
						$cid = isset( $assignee['congregationId'] ) && is_numeric( $assignee['congregationId'] )
							? (int) $assignee['congregationId']
							: 0;
						if ( $cid >= 1 && isset( $id_to_peer[ $cid ] ) ) {
							$holder_peer = $id_to_peer[ $cid ];
						} else {
							$label       = isset( $assignee['label'] ) && is_string( $assignee['label'] )
								? strtolower( trim( $assignee['label'] ) )
								: '';
							$holder_peer = '' !== $label && isset( $name_to_peer[ $label ] )
								? $name_to_peer[ $label ]
								: null;
						}
					}
				}
				$duties[] = array(
					'weekStart'    => $week_start,
					'duty'         => $duty,
					'holderPeerId' => $holder_peer,
					'rowVersion'   => 1,
					'updatedAt'    => $updated_at,
				);
			}
		}

		/**
		 * Filters maintenance cards included in the bridge snapshot.
		 *
		 * @param list<array<string,mixed>> $cards    Maintenance cards.
		 * @param string                    $hall_uid Shared Kingdom Hall identifier.
		 * @param string|null               $since    Optional ISO-8601 watermark.
		 */
		$cards = apply_filters( 'clm_hall_bridge_maintenance_cards', array(), $hall_uid, $since );

		/**
		 * Filters maintenance assignments included in the bridge snapshot.
		 *
		 * @param list<array<string,mixed>> $assignments Maintenance assignments.
		 * @param string                    $hall_uid    Shared Kingdom Hall identifier.
		 * @param string|null               $since       Optional ISO-8601 watermark.
		 */
		$assignments = apply_filters( 'clm_hall_bridge_maintenance_assignments', array(), $hall_uid, $since );

		return array(
			'version'                => self::VERSION,
			'protocol'               => self::PROTOCOL,
			'hall'                   => array(
				'hallUid'    => $hall_uid,
				'name'       => (string) ( $peer['hallName'] ?? $host_name ),
				'hostPeerId' => $host_peer_id,
				'watermark'  => $now_iso,
			),
			'peers'                  => $peers_payload,
			'hallDuties'             => $duties,
			'maintenanceCards'       => is_array( $cards ) ? array_values( $cards ) : array(),
			'maintenanceAssignments' => is_array( $assignments ) ? array_values( $assignments ) : array(),
		);
	}

	/**
	 * Fetch persisted `updated_at` timestamps from the hall_duties table keyed
	 * by `{weekStart}:{duty}`.
	 *
	 * @param string $from First Monday (YYYY-MM-DD).
	 * @param string $to   Last Monday (YYYY-MM-DD).
	 * @return array<string,string>
	 */
	private static function duty_updated_at_map( string $from, string $to ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		try {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT week_start, duty, updated_at FROM %i WHERE week_start BETWEEN %s AND %s',
					Tables::name( 'hall_duties' ),
					$from,
					$to
				),
				ARRAY_A
			);
		} catch ( \Throwable ) {
			return array();
		}
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$map = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$ws = isset( $row['week_start'] ) ? (string) $row['week_start'] : '';
			$dt = isset( $row['duty'] ) ? (string) $row['duty'] : '';
			$ua = isset( $row['updated_at'] ) ? trim( (string) $row['updated_at'] ) : '';
			if ( '' === $ws || '' === $dt || '' === $ua ) {
				continue;
			}
			$ts = strtotime( $ua . ( str_contains( $ua, 'T' ) || str_contains( $ua, 'Z' ) ? '' : ' UTC' ) );
			if ( false !== $ts ) {
				$map[ $ws . ':' . $dt ] = gmdate( 'Y-m-d\TH:i:s\Z', $ts );
			}
		}
		return $map;
	}

	/**
	 * Load decrypted bridge peers map keyed by peerId.
	 *
	 * Returns an empty array only when the stored option is absent or empty.
	 * Throws RuntimeException on corrupt, undecryptable, or malformed data so
	 * callers fail closed instead of wiping existing peers.
	 *
	 * @return array<string,array<string,mixed>>
	 * @throws \RuntimeException When the stored peers option cannot be decrypted or decoded as an array.
	 */
	public static function load_peers(): array {
		$raw = get_option( self::PEERS_SETTING_KEY, '' );
		if ( false === $raw || '' === $raw ) {
			return array();
		}
		if ( ! is_string( $raw ) ) {
			throw new \RuntimeException( 'Bridge peers option is not a string.' );
		}
		try {
			$decoded = json_decode( Crypto::decrypt( $raw, self::SECRET_PURPOSE, self::PEERS_SETTING_KEY, null ), true, 8, JSON_THROW_ON_ERROR );
		} catch ( \Throwable ) {
			throw new \RuntimeException( 'Bridge peers store could not be read.' );
		}
		if ( ! is_array( $decoded ) ) {
			throw new \RuntimeException( 'Bridge peers option did not decode to an array.' );
		}
		return $decoded;
	}

	/**
	 * Persist encrypted bridge peers map.
	 *
	 * Returns true only if JSON encoding, encryption, and option persistence
	 * succeed (including the case where the stored option already holds the
	 * exact encrypted payload).
	 *
	 * @param array<string,array<string,mixed>> $peers Peers keyed by peerId.
	 */
	public static function save_peers( array $peers ): bool {
		$encoded = wp_json_encode( $peers );
		if ( ! is_string( $encoded ) ) {
			return false;
		}
		try {
			$encrypted = Crypto::encrypt( $encoded, self::SECRET_PURPOSE, self::PEERS_SETTING_KEY, null );
		} catch ( \Throwable ) {
			return false;
		}
		if ( update_option( self::PEERS_SETTING_KEY, $encrypted, false ) ) {
			return true;
		}
		return get_option( self::PEERS_SETTING_KEY, null ) === $encrypted;
	}

	/**
	 * Load active pairing token record if present and valid.
	 *
	 * Returns null only when the stored option is absent or empty. Throws
	 * RuntimeException on corrupt, undecryptable, or malformed data.
	 *
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the stored pairing option cannot be decrypted or decoded as an array.
	 */
	public static function load_pairing(): ?array {
		$raw = get_option( self::PAIRING_SETTING_KEY, '' );
		if ( false === $raw || '' === $raw ) {
			return null;
		}
		if ( ! is_string( $raw ) ) {
			throw new \RuntimeException( 'Bridge pairing option is not a string.' );
		}
		try {
			$decoded = json_decode( Crypto::decrypt( $raw, self::SECRET_PURPOSE, self::PAIRING_SETTING_KEY, null ), true, 6, JSON_THROW_ON_ERROR );
		} catch ( \Throwable ) {
			throw new \RuntimeException( 'Bridge pairing store could not be read.' );
		}
		if ( ! is_array( $decoded ) ) {
			throw new \RuntimeException( 'Bridge pairing option did not decode to an array.' );
		}
		return $decoded;
	}

	/** Clear the single-use pairing token after consumption or expiry. */
	public static function clear_pairing(): void {
		delete_option( self::PAIRING_SETTING_KEY );
	}

	/**
	 * Create a 15-minute single-use pairing code for a partner congregation.
	 *
	 * Stores only the HMAC token hash encrypted at rest; returns the raw
	 * pairing JSON payload once so the Coordinator can share it securely.
	 *
	 * @param string $hall_name    Human-readable Kingdom Hall name.
	 * @param string $host_peer_id Lowercase peer slug for this WordPress site.
	 * @param string $hall_uid     Optional hall identifier (defaults to hall_<host_peer_id>).
	 * @return array{hallUid:string,hallName:string,hostPeerId:string,baseUrl:string,token:string,pairingPayload:string,expiresAt:string}
	 * @throws \InvalidArgumentException When the hall name, host peer ID, or hall ID is invalid.
	 * @throws \RuntimeException When the pairing record cannot be encoded.
	 */
	public static function create_pairing_code( string $hall_name, string $host_peer_id, string $hall_uid = '' ): array {
		$host_peer_id = strtolower( trim( $host_peer_id ) );
		$hall_name    = trim( $hall_name );
		$hall_uid     = '' !== trim( $hall_uid ) ? trim( $hall_uid ) : ( 'hall_' . $host_peer_id );

		if ( strlen( $hall_name ) < 2 || strlen( $hall_name ) > 120 || ! self::is_valid_peer_id( $host_peer_id ) || ! self::is_valid_bridge_id( $hall_uid ) ) {
			throw new \InvalidArgumentException( 'Valid hall name, host peer ID, and hall ID are required.' );
		}

		$raw_token  = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Random pairing token encoded for JSON transport.
		$token_hash = Crypto::token_hash( $raw_token, 'hall-bridge.pairing' );
		$expires_at = gmdate( 'Y-m-d\TH:i:s\Z', time() + 900 );
		$record     = array(
			'tokenHash'  => $token_hash,
			'hallUid'    => $hall_uid,
			'hallName'   => $hall_name,
			'hostPeerId' => $host_peer_id,
			'expiresAt'  => $expires_at,
		);

		$encoded = wp_json_encode( $record );
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'Could not encode pairing token.' );
		}
		$encrypted = Crypto::encrypt( $encoded, self::SECRET_PURPOSE, self::PAIRING_SETTING_KEY, null );
		$saved     = update_option( self::PAIRING_SETTING_KEY, $encrypted, false )
			|| get_option( self::PAIRING_SETTING_KEY, null ) === $encrypted;
		if ( ! $saved ) {
			throw new \RuntimeException( 'Could not persist pairing token.' );
		}

		$base_url = rtrim( rest_url( self::REST_NAMESPACE ), '/' );
		$payload  = wp_json_encode(
			array(
				'protocol'    => self::PROTOCOL,
				'hostBaseUrl' => $base_url,
				'hostPeerId'  => $host_peer_id,
				'hallUid'     => $hall_uid,
				'hallName'    => $hall_name,
				'token'       => $raw_token,
			)
		);

		return array(
			'hallUid'        => $hall_uid,
			'hallName'       => $hall_name,
			'hostPeerId'     => $host_peer_id,
			'baseUrl'        => $base_url,
			'token'          => $raw_token,
			'pairingPayload' => is_string( $payload ) ? $payload : '',
			'expiresAt'      => $expires_at,
		);
	}

	/**
	 * Execute a callback while holding an atomic lease lock for the bridge store.
	 *
	 * Uses a non-autoloaded option with a random ownership token and expiry
	 * recovery so concurrent pairing/peer mutations serialize cleanly.
	 *
	 * @template T
	 * @param callable():T $callback    Callback to run under the lock.
	 * @param int          $ttl_seconds Lease duration in seconds (clamped 1..60).
	 * @return T
	 * @throws \RuntimeException When the lock cannot be acquired.
	 */
	public static function with_lock( callable $callback, int $ttl_seconds = 10 ): mixed {
		$ttl     = max( 1, min( 60, $ttl_seconds ) );
		$now     = time();
		$token   = bin2hex( random_bytes( 16 ) );
		$payload = wp_json_encode(
			array(
				'token'     => $token,
				'expiresAt' => $now + $ttl,
			)
		);
		if ( ! is_string( $payload ) ) {
			throw new \RuntimeException( 'Hall Bridge store is busy.' );
		}

		$acquired = add_option( self::LOCK_OPTION_NAME, $payload, '', false );
		if ( ! $acquired ) {
			$existing_raw = get_option( self::LOCK_OPTION_NAME, '' );
			$existing     = is_string( $existing_raw ) ? json_decode( $existing_raw, true ) : null;
			$expires_at   = is_array( $existing ) ? (int) ( $existing['expiresAt'] ?? 0 ) : 0;
			if ( $expires_at > 0 && $expires_at <= $now ) {
				delete_option( self::LOCK_OPTION_NAME );
				$acquired = add_option( self::LOCK_OPTION_NAME, $payload, '', false );
			}
		}
		if ( ! $acquired ) {
			throw new \RuntimeException( 'Hall Bridge store is busy.' );
		}

		try {
			return $callback();
		} finally {
			$current_raw = get_option( self::LOCK_OPTION_NAME, '' );
			$current     = is_string( $current_raw ) ? json_decode( $current_raw, true ) : null;
			if (
				is_array( $current )
				&& isset( $current['token'] )
				&& is_string( $current['token'] )
				&& hash_equals( $token, $current['token'] )
			) {
				delete_option( self::LOCK_OPTION_NAME );
			}
		}
	}

	/**
	 * Immediately revoke a linked partner peer without deleting local history.
	 *
	 * @param string $peer_id Peer identifier to revoke.
	 * @throws \RuntimeException When the lock cannot be acquired or the stored peers map cannot be read safely.
	 */
	public static function revoke_peer( string $peer_id ): bool {
		$peer_id = strtolower( trim( $peer_id ) );
		if ( ! self::is_valid_peer_id( $peer_id ) ) {
			return false;
		}
		return self::with_lock(
			static function () use ( $peer_id ): bool {
				$peers = self::load_peers();
				if ( ! isset( $peers[ $peer_id ] ) || ! is_array( $peers[ $peer_id ] ) ) {
					return false;
				}
				$peers[ $peer_id ]['revokedAt'] = self::now_iso();
				return self::save_peers( $peers );
			}
		);
	}

	/**
	 * Link or unlink a peer record to a stable Hall_Duties integer congregationId.
	 *
	 * @param string   $peer_id         Peer identifier to update.
	 * @param int|null $congregation_id Positive congregation ID, or null to unlink.
	 * @throws \RuntimeException When the lock cannot be acquired or the stored peers map cannot be read safely.
	 */
	public static function set_peer_congregation_id( string $peer_id, ?int $congregation_id ): bool {
		$peer_id = strtolower( trim( $peer_id ) );
		if ( ! self::is_valid_peer_id( $peer_id ) ) {
			return false;
		}
		if ( null !== $congregation_id && $congregation_id < 1 ) {
			return false;
		}
		return self::with_lock(
			static function () use ( $peer_id, $congregation_id ): bool {
				$peers = self::load_peers();
				if ( ! isset( $peers[ $peer_id ] ) || ! is_array( $peers[ $peer_id ] ) ) {
					return false;
				}
				$peers[ $peer_id ]['congregationId'] = $congregation_id;
				return self::save_peers( $peers );
			}
		);
	}

	/**
	 * Convert a congregation display name to a safe lowercase peer slug.
	 *
	 * @param string $name Human-readable congregation name.
	 */
	public static function slugify_peer_id( string $name ): string {
		$slug = strtolower( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', trim( $name ) ) );
		$slug = trim( $slug, '-_' );
		if ( strlen( $slug ) < 2 ) {
			return 'host-cong';
		}
		return substr( $slug, 0, 62 );
	}

	/**
	 * Build a security-hardened JSON REST response.
	 *
	 * @param int                 $status  HTTP status code.
	 * @param array<string,mixed> $payload JSON response payload.
	 */
	public static function json_response( int $status, array $payload ): \WP_REST_Response {
		$response = new \WP_REST_Response( $payload, $status );
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		return $response;
	}

	/**
	 * Build a standardized error JSON REST response.
	 *
	 * @param int                 $status  HTTP status code.
	 * @param string              $code    Machine-readable error code.
	 * @param string              $message Human-readable error message.
	 * @param array<string,mixed> $extra   Optional additional fields.
	 */
	public static function error_response( int $status, string $code, string $message, array $extra = array() ): \WP_REST_Response {
		return self::json_response(
			$status,
			array_merge(
				array(
					'error'   => $code,
					'message' => $message,
				),
				$extra
			)
		);
	}

	/** Current UTC ISO-8601 timestamp. */
	public static function now_iso(): string {
		$timestamp = strtotime( Input::now() );
		return gmdate( 'Y-m-d\TH:i:s\Z', false !== $timestamp ? $timestamp : time() );
	}
}
