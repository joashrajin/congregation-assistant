<?php
/**
 * Admin REST routes for managing Hall Bridge peers and pairing codes.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Rest;

use CLM\OverseerSuite\Audit;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Hall_Duties;
use CLM\OverseerSuite\Hall_Bridge;

defined( 'ABSPATH' ) || exit;

/**
 * Capability-gated admin REST endpoints under clm/v1/hall-bridge/*.
 *
 * Every endpoint requires Capabilities::MANAGE_SECURITY and never exposes
 * stored peer shared secrets or raw pairing tokens in GET responses or audit
 * logs.
 */
final class Hall_Bridge_Admin_Routes {
	/** REST namespace matching Routes::NS. */
	public const REST_NAMESPACE = 'clm/v1';

	/** Hook REST route registration onto rest_api_init. */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** Register all Hall Bridge admin routes. */
	public static function routes(): void {
		$permission = Controller::permission( Capabilities::MANAGE_SECURITY );

		register_rest_route(
			self::REST_NAMESPACE,
			'/hall-bridge/peers',
			array(
				'methods'             => 'GET',
				'permission_callback' => $permission,
				'callback'            => array( self::class, 'list_peers' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/hall-bridge/pairing-code',
			array(
				'methods'             => 'POST',
				'permission_callback' => $permission,
				'callback'            => array( self::class, 'create_pairing_code' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/hall-bridge/peers/(?P<peer_id>[a-z0-9_-]{2,63})/congregation',
			array(
				'methods'             => 'POST',
				'permission_callback' => $permission,
				'callback'            => array( self::class, 'link_peer_congregation' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/hall-bridge/peers/(?P<peer_id>[a-z0-9_-]{2,63})/disconnect',
			array(
				'methods'             => 'POST',
				'permission_callback' => $permission,
				'callback'            => array( self::class, 'disconnect_peer' ),
			)
		);
	}

	/**
	 * List linked Hall Bridge peers (without secrets), active pairing status
	 * (without raw tokens), and Hall_Duties congregations for ID linking.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function list_peers( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );
		try {
			$raw_peers = Hall_Bridge::load_peers();
			$pairing   = Hall_Bridge::load_pairing();
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response(
				503,
				'clm_bridge_unavailable',
				__( 'Bridge peer or pairing store could not be read.', 'clm-overseer-suite' )
			);
		}

		$peers = array();
		foreach ( $raw_peers as $peer_key => $peer ) {
			if ( ! is_array( $peer ) ) {
				continue;
			}
			$peers[] = self::public_peer_projection( (string) $peer_key, $peer );
		}

		$pairing_status = null;
		if ( is_array( $pairing ) ) {
			$expires_at     = isset( $pairing['expiresAt'] ) && is_string( $pairing['expiresAt'] ) ? $pairing['expiresAt'] : '';
			$expires_ts     = '' !== $expires_at ? strtotime( $expires_at ) : false;
			$pairing_status = array(
				'hallUid'    => isset( $pairing['hallUid'] ) && is_string( $pairing['hallUid'] ) ? $pairing['hallUid'] : '',
				'hallName'   => isset( $pairing['hallName'] ) && is_string( $pairing['hallName'] ) ? $pairing['hallName'] : '',
				'hostPeerId' => isset( $pairing['hostPeerId'] ) && is_string( $pairing['hostPeerId'] ) ? $pairing['hostPeerId'] : '',
				'expiresAt'  => $expires_at,
				'expired'    => false !== $expires_ts && $expires_ts <= time(),
			);
		}

		$congregations          = array();
		$congregations_readable = true;
		try {
			foreach ( Hall_Duties::congregations() as $cong ) {
				if ( ! is_array( $cong ) ) {
					continue;
				}
				$id   = isset( $cong['id'] ) && is_numeric( $cong['id'] ) ? (int) $cong['id'] : 0;
				$name = isset( $cong['name'] ) && is_string( $cong['name'] ) ? $cong['name'] : '';
				if ( $id >= 1 && '' !== $name ) {
					$congregations[] = array(
						'id'   => $id,
						'name' => $name,
					);
				}
			}
		} catch ( \Throwable ) {
			$congregations          = array();
			$congregations_readable = false;
		}

		return Hall_Bridge::json_response(
			200,
			array(
				'peers'                 => $peers,
				'pairing'               => $pairing_status,
				'congregations'         => $congregations,
				'congregationsReadable' => $congregations_readable,
			)
		);
	}

	/**
	 * Generate a new 15-minute single-use Hall Bridge pairing payload.
	 *
	 * The raw pairing token is returned exactly once in this response and is
	 * never logged to the audit log.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function create_pairing_code( \WP_REST_Request $request ): \WP_REST_Response {
		$body         = self::json_body( $request );
		$hall_name    = isset( $body['hallName'] ) && is_string( $body['hallName'] ) ? trim( $body['hallName'] ) : '';
		$host_peer_id = isset( $body['hostPeerId'] ) && is_string( $body['hostPeerId'] ) ? trim( $body['hostPeerId'] ) : '';
		$hall_uid     = isset( $body['hallUid'] ) && is_string( $body['hallUid'] ) ? trim( $body['hallUid'] ) : '';

		if ( '' === $hall_name ) {
			try {
				$hall_name = trim( Congregation_Profile::congregation_name() );
			} catch ( \Throwable ) {
				$hall_name = '';
			}
		}
		if ( '' === $host_peer_id && '' !== $hall_name ) {
			$host_peer_id = Hall_Bridge::slugify_peer_id( $hall_name );
		}

		try {
			$result = Hall_Bridge::create_pairing_code( $hall_name, $host_peer_id, $hall_uid );
		} catch ( \InvalidArgumentException $error ) {
			return Hall_Bridge::error_response( 400, 'clm_bridge_invalid_pairing', $error->getMessage() );
		} catch ( \Throwable ) {
			return Hall_Bridge::error_response(
				503,
				'clm_bridge_unavailable',
				__( 'Could not create pairing code.', 'clm-overseer-suite' )
			);
		}

		self::safe_audit_log(
			'hall_bridge_pairing_created',
			$result['hallUid'],
			array(
				'expiresAt' => $result['expiresAt'],
			)
		);

		return Hall_Bridge::json_response( 200, $result );
	}

	/**
	 * Link or unlink a paired peer record to a stable Hall_Duties congregationId.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function link_peer_congregation( \WP_REST_Request $request ): \WP_REST_Response {
		$peer_id = strtolower( trim( (string) $request->get_param( 'peer_id' ) ) );
		if ( ! Hall_Bridge::is_valid_peer_id( $peer_id ) ) {
			return Hall_Bridge::error_response( 400, 'clm_bridge_invalid_peer', 'Invalid peer ID.' );
		}

		$body = self::json_body( $request );
		if ( ! array_key_exists( 'congregationId', $body ) ) {
			return Hall_Bridge::error_response( 400, 'clm_bridge_invalid_congregation', 'congregationId is required (integer ID or null).' );
		}

		$raw_cid         = $body['congregationId'];
		$congregation_id = null;
		if ( null !== $raw_cid ) {
			if ( ! is_int( $raw_cid ) || $raw_cid < 1 ) {
				return Hall_Bridge::error_response( 400, 'clm_bridge_invalid_congregation', 'congregationId must be a positive integer or null.' );
			}
			try {
				$valid_ids = self::valid_congregation_ids();
			} catch ( \Throwable ) {
				return Hall_Bridge::error_response(
					503,
					'clm_bridge_unavailable',
					__( 'Hall cleaning congregations could not be read.', 'clm-overseer-suite' )
				);
			}
			if ( ! in_array( $raw_cid, $valid_ids, true ) ) {
				return Hall_Bridge::error_response( 400, 'clm_bridge_invalid_congregation', 'Unknown Hall_Duties congregation ID.' );
			}
			$congregation_id = $raw_cid;
		}

		try {
			$peers = Hall_Bridge::load_peers();
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response(
				503,
				'clm_bridge_unavailable',
				__( 'Bridge peer store could not be read.', 'clm-overseer-suite' )
			);
		}
		if ( ! isset( $peers[ $peer_id ] ) || ! is_array( $peers[ $peer_id ] ) ) {
			return Hall_Bridge::error_response( 404, 'clm_bridge_peer_not_found', 'Peer not found.' );
		}

		try {
			$saved = Hall_Bridge::set_peer_congregation_id( $peer_id, $congregation_id );
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response(
				503,
				'clm_bridge_unavailable',
				__( 'Bridge peer store could not be read.', 'clm-overseer-suite' )
			);
		}
		if ( ! $saved ) {
			return Hall_Bridge::error_response(
				500,
				'clm_bridge_save_failed',
				__( 'Could not save peer congregation link.', 'clm-overseer-suite' )
			);
		}

		self::safe_audit_log(
			'hall_bridge_peer_linked',
			$peer_id,
			array(
				'cleared' => null === $congregation_id,
			)
		);

		return Hall_Bridge::json_response(
			200,
			array(
				'ok'             => true,
				'peerId'         => $peer_id,
				'congregationId' => $congregation_id,
			)
		);
	}

	/**
	 * Immediately revoke/disconnect a linked peer without deleting local history.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 */
	public static function disconnect_peer( \WP_REST_Request $request ): \WP_REST_Response {
		$peer_id = strtolower( trim( (string) $request->get_param( 'peer_id' ) ) );
		if ( ! Hall_Bridge::is_valid_peer_id( $peer_id ) ) {
			return Hall_Bridge::error_response( 400, 'clm_bridge_invalid_peer', 'Invalid peer ID.' );
		}

		try {
			$peers = Hall_Bridge::load_peers();
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response(
				503,
				'clm_bridge_unavailable',
				__( 'Bridge peer store could not be read.', 'clm-overseer-suite' )
			);
		}
		if ( ! isset( $peers[ $peer_id ] ) || ! is_array( $peers[ $peer_id ] ) ) {
			return Hall_Bridge::error_response( 404, 'clm_bridge_peer_not_found', 'Peer not found.' );
		}

		try {
			$saved = Hall_Bridge::revoke_peer( $peer_id );
		} catch ( \RuntimeException ) {
			return Hall_Bridge::error_response(
				503,
				'clm_bridge_unavailable',
				__( 'Bridge peer store could not be read.', 'clm-overseer-suite' )
			);
		}
		if ( ! $saved ) {
			return Hall_Bridge::error_response(
				500,
				'clm_bridge_save_failed',
				__( 'Could not disconnect peer.', 'clm-overseer-suite' )
			);
		}

		self::safe_audit_log(
			'hall_bridge_peer_disconnected',
			$peer_id,
			array(
				'status' => 'revoked',
			)
		);

		return Hall_Bridge::json_response(
			200,
			array(
				'ok'     => true,
				'peerId' => $peer_id,
				'status' => 'revoked',
			)
		);
	}

	/**
	 * Build a secret-free allowlisted view of one peer record.
	 *
	 * @param string              $peer_key Key from peers map.
	 * @param array<string,mixed> $peer     Raw decrypted peer record.
	 * @return array<string,mixed>
	 */
	public static function public_peer_projection( string $peer_key, array $peer ): array {
		$peer_id    = isset( $peer['peerId'] ) && is_string( $peer['peerId'] ) && '' !== $peer['peerId'] ? $peer['peerId'] : $peer_key;
		$revoked_at = isset( $peer['revokedAt'] ) && is_string( $peer['revokedAt'] ) && '' !== $peer['revokedAt'] ? $peer['revokedAt'] : null;
		return array(
			'peerId'         => $peer_id,
			'name'           => isset( $peer['name'] ) && is_string( $peer['name'] ) ? $peer['name'] : $peer_id,
			'role'           => isset( $peer['role'] ) && is_string( $peer['role'] ) ? $peer['role'] : 'partner',
			'platform'       => isset( $peer['platform'] ) && is_string( $peer['platform'] ) ? $peer['platform'] : 'spacefast',
			'hallUid'        => isset( $peer['hallUid'] ) && is_string( $peer['hallUid'] ) ? $peer['hallUid'] : '',
			'congregationId' => isset( $peer['congregationId'] ) && is_int( $peer['congregationId'] ) && $peer['congregationId'] >= 1 ? $peer['congregationId'] : null,
			'baseUrl'        => isset( $peer['baseUrl'] ) && is_string( $peer['baseUrl'] ) && '' !== $peer['baseUrl'] ? $peer['baseUrl'] : null,
			'pairedAt'       => isset( $peer['pairedAt'] ) && is_string( $peer['pairedAt'] ) ? $peer['pairedAt'] : '',
			'revokedAt'      => $revoked_at,
			'status'         => null !== $revoked_at ? 'revoked' : 'active',
		);
	}

	/**
	 * Fetch valid Hall_Duties integer congregation IDs.
	 *
	 * @return list<int>
	 * @throws \RuntimeException When settings cannot be read safely.
	 */
	private static function valid_congregation_ids(): array {
		$ids = array();
		foreach ( Hall_Duties::congregations() as $cong ) {
			if ( is_array( $cong ) && isset( $cong['id'] ) && is_numeric( $cong['id'] ) ) {
				$id = (int) $cong['id'];
				if ( $id >= 1 ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	/**
	 * Decode a REST request body as an associative array.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 * @return array<string,mixed>
	 */
	private static function json_body( \WP_REST_Request $request ): array {
		$params = $request->get_json_params();
		return is_array( $params ) ? $params : array();
	}

	/**
	 * Write an audit event without letting a logging error break the response.
	 *
	 * @param string              $action    Audit action name.
	 * @param string              $object_id Safe object identifier.
	 * @param array<string,mixed> $metadata  Allowlisted audit metadata (no secrets/tokens).
	 */
	private static function safe_audit_log( string $action, string $object_id, array $metadata ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		try {
			Audit::log( $action, 'hall_bridge', $object_id, null, 'success', $metadata );
		} catch ( \Throwable ) {
			// Audit failures must not crash the REST response.
			unset( $action );
		}
	}
}
