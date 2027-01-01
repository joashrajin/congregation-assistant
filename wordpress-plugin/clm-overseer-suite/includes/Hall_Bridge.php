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

	private const PEER_ID_PATTERN   = '/^[a-z0-9][a-z0-9_-]{1,62}$/D';
	private const BRIDGE_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{2,63}$/D';
	private const HEX_SHA256        = '/^[0-9a-fA-F]{64}$/D';
	private const TS_SEC_PATTERN    = '/^\d{9,12}$/D';

	/** Validate a peer slug (e.g. "riverside", "lakeside-south"). */
	public static function is_valid_peer_id( string $value ): bool {
		return 1 === preg_match( self::PEER_ID_PATTERN, $value );
	}

	/** Validate a bridge card/assignment/hall identifier. */
	public static function is_valid_bridge_id( string $value ): bool {
		return 1 === preg_match( self::BRIDGE_ID_PATTERN, $value );
	}

	/** Validate a checklist item status. */
	public static function is_valid_checklist_status( string $value ): bool {
		return '' === $value || 'done' === $value || 'na' === $value;
	}

	/**
	 * Build the deterministic path + sorted RFC 3986 query string for signing.
	 *
	 * @param string               $route_path   Path starting with / (e.g. /clm-hall-bridge/v1/changes).
	 * @param array<string,mixed>  $query_params Query parameters map.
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

	/** Build the canonical LF-separated signing string. */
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

	/** Sign a canonical bridge request with HMAC-SHA256 (lowercase hex). */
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

	/** Constant-time verification of a CLM-HALL-BRIDGE-V1 HMAC-SHA256 signature. */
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

	/** Verify Unix-seconds timestamp is within ±TIMESTAMP_SKEW_SEC. */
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

	/** Deterministic tie-break rank for checklist item statuses. */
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
	 * @param \WP_REST_Request<array<string,mixed>> $request    REST request.
	 * @param string                                $route_path Canonical route path.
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

		$peers = self::load_peers();
		$peer  = $peers[ $peer_id ] ?? null;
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

		$nonce_key = 'clm_br_n_' . substr( hash( 'sha256', $peer_id . "\0" . $nonce ), 0, 32 );
		if ( false !== get_transient( $nonce_key ) ) {
			return array(
				'ok'    => false,
				'error' => self::error_response( 401, 'clm_bridge_auth_failed', 'Unauthorized bridge request.' ),
			);
		}
		set_transient( $nonce_key, 1, self::TIMESTAMP_SKEW_SEC * 2 );

		return array(
			'ok'   => true,
			'peer' => $peer,
		);
	}

	/**
	 * Build a PII-free snapshot of hall duties (and optional maintenance data
	 * supplied by Maintenance filters once PR #749 merges).
	 *
	 * @param array<string,mixed> $peer  Authenticated peer record.
	 * @param string|null         $since Optional ISO-8601 watermark for incremental changes.
	 * @return array<string,mixed>
	 */
	public static function build_snapshot( array $peer, ?string $since = null ): array {
		$rota          = Hall_Duties::rota( null, Hall_Duties::DEFAULT_WEEKS );
		$host_name     = Congregation_Profile::congregation_name();
		$host_peer_id  = (string) ( $peer['hostPeerId'] ?? self::slugify_peer_id( $host_name ) );
		$hall_uid      = (string) ( $peer['hallUid'] ?? ( 'hall_' . $host_peer_id ) );
		$name_to_peer  = array( strtolower( $host_name ) => $host_peer_id );
		$all_peers     = self::load_peers();
		$peers_payload = array(
			array(
				'peerId'   => $host_peer_id,
				'name'     => $host_name,
				'role'     => 'host',
				'platform' => 'wordpress',
			),
		);
		foreach ( $all_peers as $pid => $p ) {
			if ( ! empty( $p['revokedAt'] ) ) {
				continue;
			}
			$pname                                 = (string) ( $p['name'] ?? $pid );
			$name_to_peer[ strtolower( $pname ) ]  = (string) $pid;
			$peers_payload[]                       = array(
				'peerId'   => (string) $pid,
				'name'     => $pname,
				'role'     => (string) ( $p['role'] ?? 'partner' ),
				'platform' => (string) ( $p['platform'] ?? 'spacefast' ),
			);
		}

		$now_iso = gmdate( 'Y-m-d\TH:i:s\Z' );
		$duties  = array();
		foreach ( $rota['weeks'] as $week ) {
			foreach ( Hall_Duties::DUTIES as $duty ) {
				$holder_name = $week[ $duty ] ?? null;
				if ( ! is_string( $holder_name ) || '' === $holder_name ) {
					continue;
				}
				$holder_peer = $name_to_peer[ strtolower( $holder_name ) ] ?? self::slugify_peer_id( $holder_name );
				$duties[]    = array(
					'weekStart'    => (string) $week['weekStart'],
					'duty'         => $duty,
					'holderPeerId' => $holder_peer,
					'rowVersion'   => 1,
					'updatedAt'    => $now_iso,
				);
			}
		}

		/** @var list<array<string,mixed>> $cards */
		$cards = apply_filters( 'clm_hall_bridge_maintenance_cards', array(), $hall_uid, $since );
		/** @var list<array<string,mixed>> $assignments */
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
	 * Load decrypted bridge peers map keyed by peerId.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function load_peers(): array {
		$raw = get_option( self::PEERS_SETTING_KEY, '' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		try {
			$decoded = json_decode( Crypto::decrypt( $raw, self::SECRET_PURPOSE, self::PEERS_SETTING_KEY, null ), true, 8, JSON_THROW_ON_ERROR );
			return is_array( $decoded ) ? $decoded : array();
		} catch ( \Throwable ) {
			return array();
		}
	}

	/**
	 * Persist encrypted bridge peers map.
	 *
	 * @param array<string,array<string,mixed>> $peers Peers keyed by peerId.
	 */
	public static function save_peers( array $peers ): void {
		$encoded = wp_json_encode( $peers );
		if ( ! is_string( $encoded ) ) {
			return;
		}
		update_option(
			self::PEERS_SETTING_KEY,
			Crypto::encrypt( $encoded, self::SECRET_PURPOSE, self::PEERS_SETTING_KEY, null ),
			false
		);
	}

	/**
	 * Load active pairing token record if present and valid.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function load_pairing(): ?array {
		$raw = get_option( self::PAIRING_SETTING_KEY, '' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		try {
			$decoded = json_decode( Crypto::decrypt( $raw, self::SECRET_PURPOSE, self::PAIRING_SETTING_KEY, null ), true, 6, JSON_THROW_ON_ERROR );
			return is_array( $decoded ) ? $decoded : null;
		} catch ( \Throwable ) {
			return null;
		}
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
		update_option(
			self::PAIRING_SETTING_KEY,
			Crypto::encrypt( $encoded, self::SECRET_PURPOSE, self::PAIRING_SETTING_KEY, null ),
			false
		);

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
	 * Immediately revoke a linked partner peer without deleting local history.
	 */
	public static function revoke_peer( string $peer_id ): bool {
		$peer_id = strtolower( trim( $peer_id ) );
		if ( ! self::is_valid_peer_id( $peer_id ) ) {
			return false;
		}
		$peers = self::load_peers();
		if ( ! isset( $peers[ $peer_id ] ) ) {
			return false;
		}
		$peers[ $peer_id ]['revokedAt'] = self::now_iso();
		self::save_peers( $peers );
		return true;
	}

	/** Convert a congregation display name to a safe lowercase peer slug. */
	public static function slugify_peer_id( string $name ): string {
		$slug = strtolower( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', trim( $name ) ) );
		$slug = trim( $slug, '-_' );
		if ( strlen( $slug ) < 2 ) {
			return 'host-cong';
		}
		return substr( $slug, 0, 62 );
	}

	/** Build a security-hardened JSON REST response. */
	public static function json_response( int $status, array $payload ): \WP_REST_Response {
		$response = new \WP_REST_Response( $payload, $status );
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		return $response;
	}

	/** Build a standardized error JSON REST response. */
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
		return gmdate( 'Y-m-d\TH:i:s\Z', strtotime( Input::now() ) ?: time() );
	}
}
