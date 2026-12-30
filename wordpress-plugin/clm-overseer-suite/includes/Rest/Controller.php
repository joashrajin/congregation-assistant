<?php
/**
 * Common REST authorization, input, response, and error handling.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Rest;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Internal_Error_Log;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Security_Hardening;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Apply consistent authorization, parsing, and private response headers. */
final class Controller {
	/**
	 * Create a capability and HTTPS permission callback.
	 *
	 * @param string $capability Required CLM capability.
	 * @return callable(\WP_REST_Request):(bool|\WP_Error) Permission callback.
	 */
	public static function permission( string $capability ): callable {
		return static function ( \WP_REST_Request $request ) use ( $capability ): bool|\WP_Error {
			unset( $request );
			if ( ! Security_Hardening::request_is_https() && ! Security_Hardening::insecure_local_development_allowed() ) {
				return new \WP_Error( 'clm_https_required', __( 'Congregation Assistant records are available only over HTTPS.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			if ( ! is_user_logged_in() ) {
				return new \WP_Error( 'rest_not_logged_in', __( 'Authentication is required.', 'clm-overseer-suite' ), array( 'status' => 401 ) );
			}
			if ( is_callable( array( Access::class, 'permission' ) ) ) {
				$result = Access::permission( $capability );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( true === $result ) {
					return true;
				}
				return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to perform this action.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			if ( current_user_can( $capability ) ) {
				return true;
			}
			return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to perform this action.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
		};
	}

	/**
	 * Add a fail-closed policy check after the ordinary authenticated capability
	 * gate.
	 *
	 * @param string                                      $capability Required CLM capability.
	 * @param callable(\WP_REST_Request):(bool|\WP_Error) $additional Additional role or object policy.
	 * @return callable(\WP_REST_Request):(bool|\WP_Error) Permission callback.
	 */
	public static function permission_with( string $capability, callable $additional ): callable {
		$baseline = self::permission( $capability );
		return static function ( \WP_REST_Request $request ) use ( $baseline, $additional ): bool|\WP_Error {
			$result = $baseline( $request );
			if ( true !== $result ) {
				return $result;
			}
			try {
				$result = $additional( $request );
			} catch ( \Throwable $error ) {
				do_action( 'clm_overseer_internal_error', 'rest_permission_policy', Internal_Error_Log::source( $error ) );
				return new \WP_Error(
					'clm_internal_error',
					__( 'The permission check could not be completed.', 'clm-overseer-suite' ),
					array( 'status' => 500 )
				);
			}
			if ( true === $result || is_wp_error( $result ) ) {
				return $result;
			}
			return new \WP_Error(
				'clm_forbidden',
				__( 'You are not allowed to perform this action.', 'clm-overseer-suite' ),
				array( 'status' => 403 )
			);
		};
	}

	/**
	 * Serialize an authenticated mutation with access provisioning and recheck
	 * the caller after the lock is acquired.
	 *
	 * The ordinary permission callback may run immediately before another
	 * request revokes the caller's capability or authoritative group scope.
	 * Holding the same mutex used by access provisioning closes that gap without
	 * changing the domain-specific row-lock order inside the callback.
	 *
	 * @param string                           $capability Required CLM capability.
	 * @param callable(\WP_REST_Request):mixed $callback Authenticated REST callback.
	 * @return callable(\WP_REST_Request):mixed Serialized REST callback.
	 */
	public static function fresh_mutation( string $capability, callable $callback ): callable {
		return static function ( \WP_REST_Request $request ) use ( $capability, $callback ): mixed {
			try {
				return Access::with_provisioning_lock(
					static function () use ( $capability, $callback, $request ): mixed {
						$permission = Access::refresh_current_user_permission( $capability );
						if ( is_wp_error( $permission ) ) {
							return $permission;
						}
						return $callback( $request );
					}
				);
			} catch ( \Throwable $error ) {
				do_action( 'clm_overseer_internal_error', 'authenticated_rest_mutation', Internal_Error_Log::source( $error ) );
				return new \WP_Error( 'clm_internal_error', __( 'The request could not be completed.', 'clm-overseer-suite' ), array( 'status' => 500 ) );
			}
		};
	}

	/**
	 * Run a domain callback with consistent private REST response handling.
	 *
	 * @param callable():mixed $callback       Domain operation.
	 * @param int              $success_status HTTP success status.
	 * @return \WP_REST_Response|\WP_Error REST response or safe error.
	 */
	public static function run( callable $callback, int $success_status = 200 ): \WP_REST_Response|\WP_Error {
		try {
			$result = $callback();
			if ( $result instanceof \WP_Error ) {
				return $result;
			}
			$response = rest_ensure_response( $result );
			$response->set_status( $success_status );
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
			$response->header( 'Pragma', 'no-cache' );
			$response->header( 'X-Content-Type-Options', 'nosniff' );
			return $response;
		} catch ( Sensitive_Domain_Error $error ) {
			return $error->wp_error();
		} catch ( Domain_Error $error ) {
			$data           = $error->data();
			$data['status'] = $error->status();
			return new \WP_Error( 'clm_' . $error->error_code(), $error->getMessage(), $data );
		} catch ( \Throwable $error ) {
			do_action( 'clm_overseer_internal_error', 'authenticated_rest', Internal_Error_Log::source( $error ) );
			return new \WP_Error( 'clm_internal_error', __( 'The request could not be completed.', 'clm-overseer-suite' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Decode a bounded JSON object with an exact key allowlist.
	 *
	 * A route whose fields are all optional passes `$empty_object_allowed`: its
	 * clients send `{}` when nothing is filled in, and that is a valid body.
	 * Every other route keeps refusing an object without fields.
	 *
	 * @param \WP_REST_Request $request              REST request.
	 * @param array<string>    $allowed              Permitted object keys.
	 * @param int              $max_bytes            Maximum encoded body length.
	 * @param bool             $empty_object_allowed Whether `{}` is a valid body for this route.
	 * @return array<string,mixed> Decoded request body.
	 * @throws Domain_Error When the body, media type, or keys are invalid.
	 */
	public static function body( \WP_REST_Request $request, array $allowed, int $max_bytes = 65536, bool $empty_object_allowed = false ): array {
		$raw = $request->get_body();
		if ( '' === $raw || strlen( $raw ) > $max_bytes ) {
			throw new Domain_Error( 'Invalid or oversized JSON body.', 413, 'too_large' );
		}
		$content_type = strtolower( (string) $request->get_header( 'content-type' ) );
		if ( ! str_starts_with( $content_type, 'application/json' ) ) {
			throw new Domain_Error( 'Content-Type must be application/json.', 415, 'unsupported_media_type' );
		}
		try {
			$body = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new Domain_Error( 'Invalid JSON body.' );
		}
		// PHP decodes both {} and [] to an empty array. Where every field is
		// optional, an empty object is what the clients send when none is
		// filled in (a card request without a note). The body decoded, so what
		// it opens with tells the object from the list.
		if ( $empty_object_allowed && array() === $body && str_starts_with( ltrim( $raw, " \t\n\r" ), '{' ) ) {
			return array();
		}
		if ( ! is_array( $body ) || array_is_list( $body ) ) {
			throw new Domain_Error( 'A JSON object is required.' );
		}
		$unknown = array_diff( array_keys( $body ), $allowed );
		if ( $unknown ) {
			// Domain_Error text becomes a JSON error, not unescaped HTML output.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new Domain_Error( 'Unknown field: ' . (string) reset( $unknown ) );
		}
		return $body;
	}

	/**
	 * Decode a body that may also be left out, as clients from before its first field do.
	 *
	 * @param \WP_REST_Request $request   REST request.
	 * @param array<string>    $allowed   Permitted object keys, all optional.
	 * @param int              $max_bytes Maximum encoded body length.
	 * @return array<string,mixed> Decoded request body.
	 * @throws Domain_Error When a body was sent and it, its media type, or its keys are invalid.
	 */
	public static function optional_body( \WP_REST_Request $request, array $allowed, int $max_bytes = 65536 ): array {
		return '' === $request->get_body() ? array() : self::body( $request, $allowed, $max_bytes, true );
	}

	/**
	 * Build a REST argument schema for a bounded plugin identifier.
	 *
	 * @param string $name Argument name.
	 * @return array<string,array<string,mixed>> REST argument schema.
	 */
	public static function id_arg( string $name = 'id' ): array {
		return array(
			$name => array(
				'type'              => 'string',
				'required'          => true,
				'validate_callback' => static fn( mixed $value ): bool => is_string( $value ) && (bool) preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ),
			),
		);
	}
}
