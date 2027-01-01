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
	 * @param \WP_REST_Request<array<string,mixed>> $request REST request.
	 */
	public static function pair_complete( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! Crypto::is_configured() ) {
			return Hall_Bridge::error_response( 503, 'clm_bridge_unavailable', 'Bridge keys are not configured.' );
		}
		$body             = $request->get_json_params();
		$raw_token        = is_array( $body ) && isset( $body['token'] ) && is_string( $body['token'] ) ? trim( $body['token'] ) : '';
		$partner_peer_id  = is_array( $body ) && isset( $body['partnerPeerId'] ) && is_string( $body['partnerPeerId'] ) ? trim( $body['partnerPeerId'] ) : '';
		$partner_name     = is_array( $body ) && isset( $body['partnerName'] ) && is_string( $body['partnerName'] ) ? trim( $body['partnerName'] ) : '';
		$partner_platform = is_array( $body ) && isset( $body['partnerPlatform'] ) && 'wordpress' === $body['partnerPlatform'] ? 'wordpress' : 'spacefast';
		$partner_base_url = is_array( $body ) && isset( $body['partnerBaseUrl'] ) && is_string( $body['partnerBaseUrl'] ) ? rtrim( trim( $body['partnerBaseUrl'] ), '/' ) : '';

		if (
			strlen( $raw_token ) < 20
			|| ! Hall_Bridge::is_valid_peer_id( $partner_peer_id )
			|| strlen( $partner_name ) < 2
			|| strlen( $partner_name ) > 120
		) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'Valid pairing token, partnerPeerId, and partnerName are required.' );
		}
		if ( '' !== $partner_base_url && ! str_starts_with( $partner_base_url, 'https://' ) ) {
			return Hall_Bridge::error_response( 400, 'invalid_request', 'partnerBaseUrl must use https://.' );
		}

		$pairing = Hall_Bridge::load_pairing();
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

		Hall_Bridge::clear_pairing();
		$secret = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Random shared secret encoded for JSON transport.
		$peers  = Hall_Bridge::load_peers();

		$peers[ $partner_peer_id ] = array(
			'peerId'     => $partner_peer_id,
			'name'       => $partner_name,
			'role'       => 'partner',
			'platform'   => $partner_platform,
			'baseUrl'    => '' !== $partner_base_url ? $partner_base_url : null,
			'hallUid'    => (string) ( $pairing['hallUid'] ?? '' ),
			'hallName'   => (string) ( $pairing['hallName'] ?? '' ),
			'hostPeerId' => (string) ( $pairing['hostPeerId'] ?? '' ),
			'secret'     => $secret,
			'revokedAt'  => null,
		);
		Hall_Bridge::save_peers( $peers );

		return Hall_Bridge::json_response(
			200,
			array(
				'version'      => Hall_Bridge::VERSION,
				'protocol'     => Hall_Bridge::PROTOCOL,
				'hall'         => array(
					'hallUid'    => (string) ( $pairing['hallUid'] ?? '' ),
					'name'       => (string) ( $pairing['hallName'] ?? '' ),
					'hostPeerId' => (string) ( $pairing['hostPeerId'] ?? '' ),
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

	/** @param \WP_REST_Request<array<string,mixed>> $request REST request. */
	public static function snapshot( \WP_REST_Request $request ): \WP_REST_Response {
		$auth = Hall_Bridge::authenticate_request( $request, '/wp-json/clm-hall-bridge/v1/snapshot' );
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		return Hall_Bridge::json_response( 200, Hall_Bridge::build_snapshot( $auth['peer'] ) );
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request REST request. */
	public static function changes( \WP_REST_Request $request ): \WP_REST_Response {
		$auth = Hall_Bridge::authenticate_request( $request, '/wp-json/clm-hall-bridge/v1/changes' );
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		$since = trim( (string) $request->get_param( 'since' ) );
		$snap  = Hall_Bridge::build_snapshot( $auth['peer'], '' !== $since ? $since : null );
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

	/** @param \WP_REST_Request<array<string,mixed>> $request REST request. */
	public static function sync_push( \WP_REST_Request $request ): \WP_REST_Response {
		$auth = Hall_Bridge::authenticate_request( $request, '/wp-json/clm-hall-bridge/v1/sync/push' );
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
		 */
		$result = apply_filters(
			'clm_hall_bridge_apply_push',
			array(
				'applied'   => 0,
				'skipped'   => 0,
				'conflicts' => array(),
				'watermark' => is_string( $body['watermark'] ?? null ) ? $body['watermark'] : Hall_Bridge::now_iso(),
			),
			$body,
			$auth['peer']
		);

		$conflicts = is_array( $result['conflicts'] ?? null ) ? $result['conflicts'] : array();
		return Hall_Bridge::json_response( count( $conflicts ) > 0 ? 409 : 200, is_array( $result ) ? $result : array() );
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request REST request. */
	public static function assignment_checklist( \WP_REST_Request $request ): \WP_REST_Response {
		$assignment_id = trim( (string) $request->get_param( 'id' ) );
		$auth          = Hall_Bridge::authenticate_request(
			$request,
			'/wp-json/clm-hall-bridge/v1/maintenance/assignments/' . $assignment_id . '/checklist'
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
		$result = apply_filters( 'clm_hall_bridge_assignment_checklist', null, $assignment_id, $body, $auth['peer'] );
		if ( ! is_array( $result ) ) {
			return Hall_Bridge::error_response( 501, 'maintenance_bridge_unavailable', 'Maintenance Task Cards module is not active on this WordPress site yet.' );
		}
		$status = isset( $result['status'] ) ? (int) $result['status'] : 200;
		unset( $result['status'] );
		return Hall_Bridge::json_response( $status, $result );
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request REST request. */
	public static function assignment_complete( \WP_REST_Request $request ): \WP_REST_Response {
		$assignment_id = trim( (string) $request->get_param( 'id' ) );
		$auth          = Hall_Bridge::authenticate_request(
			$request,
			'/wp-json/clm-hall-bridge/v1/maintenance/assignments/' . $assignment_id . '/complete'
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
		$result = apply_filters( 'clm_hall_bridge_assignment_complete', null, $assignment_id, $body, $auth['peer'] );
		if ( ! is_array( $result ) ) {
			return Hall_Bridge::error_response( 501, 'maintenance_bridge_unavailable', 'Maintenance Task Cards module is not active on this WordPress site yet.' );
		}
		$status = isset( $result['status'] ) ? (int) $result['status'] : 200;
		unset( $result['status'] );
		return Hall_Bridge::json_response( $status, $result );
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request REST request. */
	public static function disconnect( \WP_REST_Request $request ): \WP_REST_Response {
		$auth = Hall_Bridge::authenticate_request( $request, '/wp-json/clm-hall-bridge/v1/disconnect' );
		if ( ! $auth['ok'] ) {
			return $auth['error'];
		}
		$peer_id = (string) ( $auth['peer']['peerId'] ?? '' );
		$peers   = Hall_Bridge::load_peers();
		if ( isset( $peers[ $peer_id ] ) ) {
			$peers[ $peer_id ]['revokedAt'] = Hall_Bridge::now_iso();
			Hall_Bridge::save_peers( $peers );
		}
		return Hall_Bridge::json_response(
			200,
			array(
				'disconnected' => true,
				'peerId'       => $peer_id,
			)
		);
	}
}
