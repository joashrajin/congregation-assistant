<?php
/**
 * REST routes for clm-hall-bridge/v1.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Rest;

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Hall_Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Registers /wp-json/clm-hall-bridge/v1/* endpoints mirroring the SpacePress
 * /clm-hall-bridge/v1/* surface so WordPress <-> Spacefast, Spacefast <->
 * Spacefast, and WordPress <-> WordPress all speak one contract.
 */
final class Hall_Bridge_Routes {
	/** Hook REST route registration onto rest_api_init. */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** Register all clm-hall-bridge/v1 routes. */
	public static function routes(): void {
		register_rest_route(
			Hall_Bridge::REST_NAMESPACE,
			'/pair/complete',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'pair_complete' ),
			)
		);
		register_rest_route(
			Hall_Bridge::REST_NAMESPACE,
			'/snapshot',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'snapshot' ),
			)
		);
		register_rest_route(
			Hall_Bridge::REST_NAMESPACE,
			'/changes',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'changes' ),
			)
		);
		register_rest_route(
			Hall_Bridge::REST_NAMESPACE,
			'/sync/push',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'sync_push' ),
			)
		);
		register_rest_route(
			Hall_Bridge::REST_NAMESPACE,
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_.:-]+)/checklist',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'assignment_checklist' ),
			)
		);
		register_rest_route(
			Hall_Bridge::REST_NAMESPACE,
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_.:-]+)/complete',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'assignment_complete' ),
			)
		);
		register_rest_route(
			Hall_Bridge::REST_NAMESPACE,
			'/disconnect',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'disconnect' ),
			)
		);
	}

	/**
	 * Exchange a single-use pairing token for a per-peer 256-bit shared secret.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function pair_complete( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! Crypto::is_configured() ) {
			return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Bridge keys are not configured.' );
		}
		$body             = $request->get_json_params();
		$raw_token        = is_array( $body ) && isset( $body['token'] ) && is_string( $body['token'] ) ? trim( $body['token'] ) : '';
		$partner_peer_id  = is_array( $body ) && isset( $body['partnerPeerId'] ) && is_string( $body['partnerPeerId'] ) ? trim( $body['partnerPeerId'] ) : '';
		$partner_name     = is_array( $body ) && isset( $body['partnerName'] ) && is_string( $body['partnerName'] ) ? trim( $body['partnerName'] ) : '';
		$partner_platform = is_array( $body ) && isset( $body['partnerPlatform'] ) && 'wordpress' === $body['partnerPlatform'] ? 'wordpress' : 'spacefast'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Wire protocol enum value is lowercase "wordpress".
		$partner_base_url = is_array( $body ) && isset( $body['partnerBaseUrl'] ) && is_string( $body['partnerBaseUrl'] ) ? rtrim( trim( $body['partnerBaseUrl'] ), '/' ) : '';
		$congregation_id  = null;

		if ( is_array( $body ) && array_key_exists( 'congregationId', $body ) && null !== $body['congregationId'] ) {
			if ( ! is_int( $body['congregationId'] ) || $body['congregationId'] < 1 ) {
				return Hall_Bridge::error_response( 400, 'invalid_request', 'congregationId must be a positive integer.' );
			}
			$congregation_id = $body['congregationId'];
		}

		if (
			strlen( $raw_token ) < 20
			|| ! Hall_Bridge::is_valid_peer_id( $partner_peer_id )
			|| strlen( $partner_name ) < 2
			|| strlen( $partner_name ) > 120
		) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'Valid pairing token, partnerPeerId, and partnerName are required.' );
		}
		if ( '' !== $partner_base_url && ! Hall_Bridge::is_valid_outbound_https_url( $partner_base_url ) ) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'partnerBaseUrl must be a public https:// URL on port 443.' );
		}

		try {
			return Hall_Bridge::with_lock(
				static function () use ( $raw_token, $partner_peer_id, $partner_name, $partner_platform, $partner_base_url, $congregation_id ): \WP_REST_Response {
					try {
						$pairing = Hall_Bridge::load_pairing();
					} catch ( \RuntimeException ) {
						return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Bridge pairing store could not be read.' );
					}

					if ( ! is_array( $pairing ) || empty( $pairing['tokenHash'] ) || empty( $pairing['expiresAt'] ) ) {
						return Hall_Bridge::error_response( 401, 'clm_bridge_pairing_invalid', 'Pairing token is invalid or already used.' );
					}
					$expires_ts = strtotime( (string) $pairing['expiresAt'] );
					if ( false === $expires_ts || $expires_ts <= time() ) {
						Hall_Bridge::clear_pairing();
						return Hall_Bridge::error_response( 401, 'clm_bridge_pairing_expired', 'Pairing token has expired.' );
					}
					$token_hash = Crypto::token_hash( $raw_token, 'hall-bridge.pairing' );
					if ( ! hash_equals( (string) $pairing['tokenHash'], $token_hash ) ) {
						return Hall_Bridge::error_response( 401, 'clm_bridge_pairing_invalid', 'Pairing token is invalid or already used.' );
					}

					$host_peer_id = (string) ( $pairing['hostPeerId'] ?? '' );
					$hall_uid     = (string) ( $pairing['hallUid'] ?? '' );
					if ( $partner_peer_id === $host_peer_id ) {
						return Hall_Bridge::error_response( 409, 'clm_bridge_peer_conflict', 'Partner peer ID conflicts with the host peer ID.' );
					}

					try {
						$peers = Hall_Bridge::load_peers();
					} catch ( \RuntimeException ) {
						return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Bridge peer store could not be read.' );
					}

					if ( array_key_exists( $partner_peer_id, $peers ) ) {
						$existing = $peers[ $partner_peer_id ];
						// @phpstan-ignore function.alreadyNarrowedType
						if ( ! is_array( $existing ) ) {
							return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Bridge peer store entry is invalid.' );
						}
						$is_revoked = isset( $existing['revokedAt'] ) && is_string( $existing['revokedAt'] ) && '' !== $existing['revokedAt'];
						$is_partner = 'partner' === ( $existing['role'] ?? '' );
						$same_hall  = (string) ( $existing['hallUid'] ?? '' ) === $hall_uid;
						if ( ! ( $is_revoked && $is_partner && $same_hall ) ) {
							return Hall_Bridge::error_response( 409, 'clm_bridge_peer_conflict', 'Peer ID is already registered.' );
						}
					}

					$secret = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Random shared secret encoded for JSON transport.

					$peers[ $partner_peer_id ] = array(
						'peerId'         => $partner_peer_id,
						'name'           => $partner_name,
						'role'           => 'partner',
						'platform'       => $partner_platform,
						'hallUid'        => $hall_uid,
						'hallName'       => (string) ( $pairing['hallName'] ?? '' ),
						'hostPeerId'     => $host_peer_id,
						'congregationId' => $congregation_id,
						'baseUrl'        => '' !== $partner_base_url ? $partner_base_url : null,
						'secret'         => $secret,
						'pairedAt'       => Hall_Bridge::now_iso(),
						'revokedAt'      => null,
					);

					if ( ! Hall_Bridge::save_peers( $peers ) ) {
						return Hall_Bridge::error_response( 503, 'clm_bridge_storage_error', 'Could not persist bridge peer record.' );
					}

					Hall_Bridge::clear_pairing();

					return Hall_Bridge::json_response(
						200,
						array(
							'version'      => Hall_Bridge::VERSION,
							'protocol'     => Hall_Bridge::PROTOCOL,
							'hall'         => array(
								'hallUid'    => $hall_uid,
								'name'       => (string) ( $pairing['hallName'] ?? '' ),
								'hostPeerId' => $host_peer_id,
							),
							'peer'         => array(
								'peerId'   => $partner_peer_id,
								'name'     => $partner_name,
								'role'     => 'partner',
								'platform' => $partner_platform,
							),
							'bridgeSecret' => $secret,
						)
					);
				}
			);
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Hall Bridge store is busy.' );
		}
	}

	/**
	 * Return a full PII-free bridge snapshot.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function snapshot( \WP_REST_Request $request ): \WP_REST_Response {
		$auth = Hall_Bridge::authenticate_request( $request, Hall_Bridge::canonical_route_path( '/snapshot' ) );
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		try {
			return Hall_Bridge::json_response( 200, Hall_Bridge::build_snapshot( $auth['peer'] ) );
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Bridge snapshot could not be read.' );
		}
	}

	/**
	 * Return incremental bridge changes since the provided watermark.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function changes( \WP_REST_Request $request ): \WP_REST_Response {
		$auth = Hall_Bridge::authenticate_request( $request, Hall_Bridge::canonical_route_path( '/changes' ) );
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		$since = trim( (string) $request->get_param( 'since' ) );
		try {
			$snap = Hall_Bridge::build_snapshot( $auth['peer'], '' !== $since ? $since : null );
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Bridge changes could not be read.' );
		}
		return Hall_Bridge::json_response(
			200,
			array(
				'version'                => Hall_Bridge::VERSION,
				'protocol'               => Hall_Bridge::PROTOCOL,
				'hallUid'                => $snap['hall']['hallUid'],
				'since'                  => '' !== $since ? $since : null,
				'watermark'              => $snap['hall']['watermark'],
				'hallDuties'             => $snap['hallDuties'],
				'maintenanceCards'       => $snap['maintenanceCards'],
				'maintenanceAssignments' => $snap['maintenanceAssignments'],
			)
		);
	}

	/**
	 * Accept pushed bridge changes when a handler filter is registered.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function sync_push( \WP_REST_Request $request ): \WP_REST_Response {
		$auth = Hall_Bridge::authenticate_request( $request, Hall_Bridge::canonical_route_path( '/sync/push' ) );
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'Request body must be a JSON object.' );
		}

		/**
		 * Allows Domain\Maintenance (once PR #749 lands) and custom integrations
		 * to apply pushed hallDuties, maintenanceCards, and maintenanceAssignments.
		 *
		 * Defaults to null so the endpoint fails closed with HTTP 501 instead of
		 * returning HTTP 200 while saving nothing.
		 *
		 * @param array<string,mixed>|null $result Handler result or null when unhandled.
		 * @param array<string,mixed>      $body   Decoded JSON push payload.
		 * @param array<string,mixed>      $peer   Authenticated peer record.
		 */
		$result = apply_filters( 'clm_hall_bridge_apply_push', null, $body, $auth['peer'] );
		if ( ! is_array( $result ) ) {
			return Hall_Bridge::error_response( 501, 'hall_bridge_sync_unavailable', 'Hall bridge push handler is not active on this WordPress site yet.' );
		}

		$conflicts = is_array( $result['conflicts'] ?? null ) ? $result['conflicts'] : array();
		return Hall_Bridge::json_response( count( $conflicts ) > 0 ? 409 : 200, $result );
	}

	/**
	 * Forward a maintenance assignment checklist update to its handler.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function assignment_checklist( \WP_REST_Request $request ): \WP_REST_Response {
		$assignment_id = trim( (string) $request->get_param( 'id' ) );
		$auth          = Hall_Bridge::authenticate_request(
			$request,
			Hall_Bridge::canonical_route_path( '/maintenance/assignments/' . $assignment_id . '/checklist' )
		);
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		if ( ! Hall_Bridge::is_valid_bridge_id( $assignment_id ) ) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'Valid assignment ID is required.' );
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'Request body must be a JSON object.' );
		}

		/**
		 * Filters maintenance assignment checklist updates from a bridge peer.
		 *
		 * @param array<string,mixed>|null $result        Handler result or null when unavailable.
		 * @param string                   $assignment_id Assignment identifier.
		 * @param array<string,mixed>      $body          Decoded JSON payload.
		 * @param array<string,mixed>      $peer          Authenticated peer record.
		 */
		$result = apply_filters( 'clm_hall_bridge_assignment_checklist', null, $assignment_id, $body, $auth['peer'] );
		if ( ! is_array( $result ) ) {
			return Hall_Bridge::error_response( 501, 'maintenance_bridge_unavailable', 'Maintenance Task Cards module is not active on this WordPress site yet.' );
		}
		$status = isset( $result['status'] ) ? (int) $result['status'] : 200;
		unset( $result['status'] );
		return Hall_Bridge::json_response( $status, $result );
	}

	/**
	 * Forward a maintenance assignment completion update to its handler.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function assignment_complete( \WP_REST_Request $request ): \WP_REST_Response {
		$assignment_id = trim( (string) $request->get_param( 'id' ) );
		$auth          = Hall_Bridge::authenticate_request(
			$request,
			Hall_Bridge::canonical_route_path( '/maintenance/assignments/' . $assignment_id . '/complete' )
		);
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		if ( ! Hall_Bridge::is_valid_bridge_id( $assignment_id ) ) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'Valid assignment ID is required.' );
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'Request body must be a JSON object.' );
		}

		/**
		 * Filters maintenance assignment completion updates from a bridge peer.
		 *
		 * @param array<string,mixed>|null $result        Handler result or null when unavailable.
		 * @param string                   $assignment_id Assignment identifier.
		 * @param array<string,mixed>      $body          Decoded JSON payload.
		 * @param array<string,mixed>      $peer          Authenticated peer record.
		 */
		$result = apply_filters( 'clm_hall_bridge_assignment_complete', null, $assignment_id, $body, $auth['peer'] );
		if ( ! is_array( $result ) ) {
			return Hall_Bridge::error_response( 501, 'maintenance_bridge_unavailable', 'Maintenance Task Cards module is not active on this WordPress site yet.' );
		}
		$status = isset( $result['status'] ) ? (int) $result['status'] : 200;
		unset( $result['status'] );
		return Hall_Bridge::json_response( $status, $result );
	}

	/**
	 * Revoke the authenticated peer while retaining historical local records.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function disconnect( \WP_REST_Request $request ): \WP_REST_Response {
		$auth = Hall_Bridge::authenticate_request( $request, Hall_Bridge::canonical_route_path( '/disconnect' ) );
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		$peer_id = (string) ( $auth['peer']['peerId'] ?? '' );
		try {
			return Hall_Bridge::with_lock(
				static function () use ( $peer_id ): \WP_REST_Response {
					try {
						$peers = Hall_Bridge::load_peers();
					} catch ( \RuntimeException ) {
						return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Bridge peer store could not be read.' );
					}
					if ( isset( $peers[ $peer_id ] ) && is_array( $peers[ $peer_id ] ) ) {
						$peers[ $peer_id ]['revokedAt'] = Hall_Bridge::now_iso();
						if ( ! Hall_Bridge::save_peers( $peers ) ) {
							return Hall_Bridge::error_response( 503, 'clm_bridge_storage_error', 'Could not persist bridge peer revocation.' );
						}
					}
					return Hall_Bridge::json_response(
						200,
						array(
							'disconnected' => true,
							'peerId'       => $peer_id,
						)
					);
				}
			);
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Hall Bridge store is busy.' );
		}
	}
}
