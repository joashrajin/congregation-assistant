<?php
/**
 * Drives the plugin's registered REST routes the way WordPress dispatches them.
 *
 * A route test that calls a domain method, or Mobile::something(), directly
 * skips everything between the client and that method: the route's pattern,
 * its permission callback (the signed-device check and its scopes, or the
 * WordPress capability), Controller::body()'s parsing of the exact bytes the
 * client sent, and the filter that writes binary answers. Two defects that
 * made a route unusable lived there. This harness goes through all of it.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Rest\Mobile_Routes;
use CLM\OverseerSuite\Rest\Routes;

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/** Minimal REST response, as MobileBackendTest declares it, for running one file alone. */
	class WP_REST_Response {
		/** @var array<string,string> */
		private array $headers = array();

		public function __construct( private mixed $data = null, private int $status = 200 ) {}

		public function get_status(): int {
			return $this->status;
		}

		public function set_status( int $status ): void {
			$this->status = $status;
		}

		public function header( string $name, string $value ): void {
			$this->headers[ $name ] = $value;
		}
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	/**
	 * Capture one REST route, as RoleAuthorizationMatrixTest does.
	 *
	 * @param array<string,mixed> $args
	 */
	function register_rest_route( string $namespace, string $route, array $args = array(), bool $override = false ): bool {
		unset( $override );
		$GLOBALS['clm_test_registered_rest_routes'][] = array(
			'namespace' => $namespace,
			'route'     => $route,
			'args'      => $args,
		);
		return true;
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	/** Wrap a REST callback's result, as WordPress does. */
	function rest_ensure_response( mixed $response ): WP_REST_Response {
		return $response instanceof WP_REST_Response ? $response : new WP_REST_Response( $response );
	}
}

/**
 * The connected devices, their replay markers and the abuse-control counters,
 * in front of another wpdb double that holds a test's own records.
 *
 * Everything the signed-device check reads or writes is answered here from
 * real stored rows (public key, token hash, scopes, expiry), so
 * Mobile::permission() runs unchanged. Every other statement goes to the
 * inner double untouched.
 */
final class SignedDeviceWpdb {
	public string $prefix  = 'wp_';
	public string $options = 'wp_options';
	public string $users   = 'wp_users';
	/** @var array<string,array<string,mixed>> Stored device rows by id. */
	public array $devices = array();
	/** @var list<string> Publishers who are current: active, not past their last day, in an active group. */
	public array $currentPublishers = array();
	/** @var list<string> Publishers ticked Territory servant. */
	public array $servants = array();
	/** @var array<int,array{participant_id:string,group_id:int,first_name:string,last_name:string}> Account links by WordPress user id. */
	public array $links = array();
	/** @var array<int,list<int>> Active group scope of each WordPress account. */
	public array $userGroups = array();
	/** @var list<int> Every active group. */
	public array $activeGroups = array( 1 );
	/**
	 * Statements a test answers itself, before anything else: each is given
	 * the wpdb method (a read, query(), insert() or update()), the query, its arguments
	 * and the call's own arguments, and returns self::pass() to leave the
	 * statement to the next in line.
	 *
	 * @var list<callable(string,string,array<int,mixed>,array<int,mixed>):mixed>
	 */
	public array $intercept = array();
	/** @var array<string,string> */
	private array $nonces = array();
	/** @var array<string,string> */
	private array $abuse = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function __construct( public object $inner ) {}

	/** What an interceptor returns for a statement it does not answer. */
	public static function pass(): object {
		static $pass = null;
		$pass      ??= new stdClass();
		return $pass;
	}

	/**
	 * @param array{query:string,args:list<mixed>} $statement
	 * @param array<int,mixed>                     $call
	 */
	private function intercepted( string $method, array $statement, array $call ): mixed {
		foreach ( $this->intercept as $interceptor ) {
			$answer = $interceptor( $method, $statement['query'], $statement['args'], $call );
			if ( self::pass() !== $answer ) {
				return $answer;
			}
		}
		return self::pass();
	}

	public function __get( string $name ): mixed {
		return $this->inner->$name;
	}

	public function __set( string $name, mixed $value ): void {
		$this->inner->$name = $value;
	}

	public function __isset( string $name ): bool {
		return isset( $this->inner->$name );
	}

	/** @param list<mixed> $arguments */
	public function __call( string $name, array $arguments ): mixed {
		return $this->inner->$name( ...$arguments );
	}

	/** Declared, not forwarded: the plugin asks whether wpdb has it before it looks for a table. */
	public function esc_like( string $text ): string {
		return method_exists( $this->inner, 'esc_like' ) ? (string) $this->inner->esc_like( $text ) : addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = (string) $this->inner->prepare( $query, ...$args );
		$this->prepared[ $token ] = array(
			'query' => $query,
			'args'  => $args,
		);
		return $token;
	}

	/** @return array{query:string,args:list<mixed>} */
	private function statement( string $token ): array {
		return $this->prepared[ $token ] ?? array(
			'query' => $token,
			'args'  => array(),
		);
	}

	private function table( mixed $name, string $suffix ): bool {
		return is_string( $name ) && str_ends_with( $name, $suffix );
	}

	/** @return array<string,mixed>|null */
	private function link_row( int $user_id ): ?array {
		$link = $this->links[ $user_id ] ?? null;
		if ( ! is_array( $link ) ) {
			return null;
		}
		$current = in_array( $link['participant_id'], $this->currentPublishers, true );
		return array(
			'id'                 => 'link-' . $user_id,
			'wp_user_id'         => $user_id,
			'participant_id'     => $link['participant_id'],
			'updated_at'         => '2030-01-01 00:00:00',
			'group_id'           => $link['group_id'],
			'first_name'         => $link['first_name'],
			'last_name'          => $link['last_name'],
			'participant_active' => $current ? 1 : 0,
			'group_label'        => 'Group ' . $link['group_id'],
			'group_active'       => in_array( $link['group_id'], $this->activeGroups, true ) ? 1 : 0,
			'group_deleted_at'   => null,
		);
	}

	public function get_row( string $token, mixed $output = 'OBJECT' ): mixed {
		$statement = $this->statement( $token );
		$query     = $statement['query'];
		$args      = $statement['args'];
		$answer    = $this->intercepted( 'get_row', $statement, array( $output ) );
		if ( self::pass() !== $answer ) {
			return $answer;
		}
		if ( $this->table( $args[0] ?? null, 'clm_mobile_devices' ) ) {
			$device = $this->devices[ (string) ( $args[1] ?? '' ) ] ?? null;
			if ( ! is_array( $device ) ) {
				return null;
			}
			if ( str_contains( $query, 'access_token_hash = %s' ) && ! hash_equals( (string) $device['access_token_hash'], (string) ( $args[2] ?? '' ) ) ) {
				return null;
			}
			return str_contains( $query, 'SELECT revoked_at FROM' ) ? array( 'revoked_at' => $device['revoked_at'] ) : $device;
		}
		if (
			$this->table( $args[0] ?? null, 'clm_user_links' )
			&& $this->table( $args[1] ?? null, 'clm_participants' )
			&& $this->table( $args[2] ?? null, 'clm_groups' )
		) {
			return $this->link_row( (int) ( $args[3] ?? 0 ) );
		}
		return $this->inner->get_row( $token, $output );
	}

	public function get_var( string $token ): mixed {
		$statement = $this->statement( $token );
		$query     = $statement['query'];
		$args      = $statement['args'];
		$answer    = $this->intercepted( 'get_var', $statement, array() );
		if ( self::pass() !== $answer ) {
			return $answer;
		}
		if ( 'SELECT DATABASE()' === $query ) {
			return 'clm_test';
		}
		if ( str_contains( $query, 'GET_LOCK(' ) || str_contains( $query, 'RELEASE_LOCK(' ) ) {
			return '1';
		}
		if ( str_contains( $query, 'SELECT option_value FROM %i WHERE option_name = %s' ) ) {
			return $this->abuse[ (string) ( $args[1] ?? '' ) ] ?? null;
		}
		// Mobile::assert_device_target_active(): the phone's publisher is still current.
		if ( str_contains( $query, 'SELECT p.id FROM %i p INNER JOIN %i g ON g.id = p.group_id WHERE p.id = %s AND p.active = 1' ) ) {
			$id = (string) ( $args[2] ?? '' );
			return in_array( $id, $this->currentPublishers, true ) ? $id : null;
		}
		if ( str_contains( $query, 'SELECT p.is_territory_servant FROM %i p' ) ) {
			$id = (string) ( $args[2] ?? '' );
			if ( ! in_array( $id, $this->currentPublishers, true ) ) {
				return null;
			}
			return in_array( $id, $this->servants, true ) ? '1' : '0';
		}
		if ( str_contains( $query, 'SELECT 1 FROM %i WHERE id = %d AND active = 1' ) ) {
			return in_array( (int) ( $args[1] ?? 0 ), $this->activeGroups, true ) ? '1' : null;
		}
		return $this->inner->get_var( $token );
	}

	public function get_results( string $token, mixed $output = 'OBJECT' ): mixed {
		$statement = $this->statement( $token );
		$query     = $statement['query'];
		$args      = $statement['args'];
		$answer    = $this->intercepted( 'get_results', $statement, array( $output ) );
		if ( self::pass() !== $answer ) {
			return $answer;
		}
		if ( str_contains( $query, 'SELECT option_name, option_value FROM %i' ) ) {
			return array();
		}
		if ( str_contains( $query, 'SELECT og.user_id, og.group_id' ) ) {
			$rows = array();
			foreach ( array_map( 'intval', array_slice( $args, 2 ) ) as $user_id ) {
				foreach ( $this->userGroups[ $user_id ] ?? array() as $group_id ) {
					$rows[] = array(
						'user_id'  => $user_id,
						'group_id' => $group_id,
					);
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'WHERE l.participant_id IS NOT NULL AND l.wp_user_id IN (' ) ) {
			$rows = array();
			foreach ( array_map( 'intval', array_slice( $args, 3 ) ) as $user_id ) {
				$row = $this->link_row( $user_id );
				if ( is_array( $row ) ) {
					$rows[] = $row;
				}
			}
			return $rows;
		}
		return $this->inner->get_results( $token, $output );
	}

	public function get_col( string $token, int $column = 0 ): mixed {
		unset( $column );
		$statement = $this->statement( $token );
		$query     = $statement['query'];
		$args      = $statement['args'];
		$answer    = $this->intercepted( 'get_col', $statement, array() );
		if ( self::pass() !== $answer ) {
			return $answer;
		}
		if ( str_contains( $query, 'SELECT id FROM %i WHERE active = 1 AND deleted_at IS NULL' ) ) {
			return $this->activeGroups;
		}
		if ( str_contains( $query, 'SELECT og.group_id' ) ) {
			return $this->userGroups[ (int) ( $args[2] ?? 0 ) ] ?? array();
		}
		if ( str_contains( $query, 'SELECT l.wp_user_id FROM %i l' ) && str_contains( $query, 'p.is_territory_servant = 1' ) ) {
			$matched = array();
			foreach ( array_map( 'intval', array_slice( $args, 3, -1 ) ) as $user_id ) {
				$link = $this->links[ $user_id ] ?? null;
				if ( is_array( $link ) && in_array( $link['participant_id'], $this->servants, true ) && in_array( $link['participant_id'], $this->currentPublishers, true ) ) {
					$matched[] = $user_id;
				}
			}
			return $matched;
		}
		return $this->inner->get_col( $token );
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): mixed {
		// For an insert, an interceptor is given the table as the query and the row as its only argument.
		$answer = $this->intercepted(
			'insert',
			array(
				'query' => $table,
				'args'  => array( $data ),
			),
			array()
		);
		if ( self::pass() !== $answer ) {
			return $answer;
		}
		if ( str_ends_with( $table, 'clm_mobile_request_nonces' ) ) {
			$hash = (string) $data['nonce_hash'];
			if ( isset( $this->nonces[ $hash ] ) ) {
				$this->inner->last_error = 'Duplicate entry';
				return false;
			}
			$this->nonces[ $hash ] = (string) $data['expires_at'];
			return 1;
		}
		return $this->inner->insert( $table, $data, $format );
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): mixed {
		// For an update, an interceptor is given the table as the query, and the values and the row they are for.
		$answer = $this->intercepted(
			'update',
			array(
				'query' => $table,
				'args'  => array( $data, $where ),
			),
			array()
		);
		if ( self::pass() !== $answer ) {
			return $answer;
		}
		if ( str_ends_with( $table, 'clm_mobile_devices' ) ) {
			$id = (string) ( $where['id'] ?? '' );
			if ( ! isset( $this->devices[ $id ] ) ) {
				return 0;
			}
			$this->devices[ $id ] = array_merge( $this->devices[ $id ], $data );
			return 1;
		}
		return $this->inner->update( $table, $data, $where, $format, $where_format );
	}

	public function query( string $token ): mixed {
		$statement = $this->statement( $token );
		$query     = $statement['query'];
		$args      = $statement['args'];
		$answer    = $this->intercepted( 'query', $statement, array() );
		if ( self::pass() !== $answer ) {
			return $answer;
		}
		if ( str_contains( $query, 'INSERT INTO %i (option_name, option_value, autoload)' ) ) {
			$this->abuse[ (string) ( $args[1] ?? '' ) ] = (string) ( $args[2] ?? '' );
			return 1;
		}
		if ( str_contains( $query, 'DELETE FROM %i WHERE option_name = %s' ) ) {
			unset( $this->abuse[ (string) ( $args[1] ?? '' ) ] );
			return 1;
		}
		return $this->inner->query( $token );
	}
}

/** One connected phone or web app: its stored row and the secrets only the client holds. */
final class SignedDevice {
	public function __construct(
		public readonly string $id,
		public readonly string $token,
		public readonly OpenSSLAsymmetricKey $key,
		public readonly string $platform
	) {}
}

/** One answer as the client receives it. */
final class RouteAnswer {
	/**
	 * @param array<string,string> $headers
	 */
	public function __construct(
		public readonly int $status,
		public readonly mixed $json,
		public readonly string $errorCode,
		public readonly string $errorMessage,
		public readonly array $headers,
		public readonly string $bytes
	) {}
}

/**
 * Registers the plugin's real routes and answers requests through them:
 * route match, argument validation, permission callback, callback, and the
 * `rest_pre_serve_request` handler that writes binary answers.
 */
final class RestRouteHarness {
	private static int $nonce = 0;

	/** Register every route of both namespaces afresh. */
	public static function register(): void {
		$GLOBALS['clm_test_registered_rest_routes'] = array();
		Routes::routes();
		Mobile_Routes::routes();
	}

	/**
	 * Store a connected device with a fresh key pair and access token.
	 *
	 * @param array<string,mixed> $row Mode, scopes, platform and identity; the rest is filled in.
	 */
	public static function connect( SignedDeviceWpdb $db, string $id, array $row ): SignedDevice {
		$key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
		if ( ! $key instanceof OpenSSLAsymmetricKey ) {
			throw new RuntimeException( 'A device key could not be made.' );
		}
		$details = openssl_pkey_get_details( $key );
		$public  = (string) preg_replace( '/-----[^-]+-----|\s+/', '', (string) ( is_array( $details ) ? $details['key'] : '' ) );
		$token   = rtrim( strtr( base64_encode( hash( 'sha256', 'route-harness-token-' . $id, true ) ), '+/', '-_' ), '=' );

		$db->devices[ $id ] = $row + array(
			'id'                  => $id,
			'participant_id'      => null,
			'wp_user_id'          => null,
			'issuer_session_hash' => str_repeat( 'a', 64 ),
			'platform'            => 'android',
			'created_by'          => 1,
			'public_key_der'      => $public,
			'access_token_hash'   => Crypto::token_hash( $token, 'mobile.access' ),
			'access_expires_at'   => '2099-01-01 00:00:00',
			'refresh_token_hash'  => Crypto::token_hash( $token . 'r', 'mobile.refresh' ),
			'refresh_expires_at'  => '2099-01-01 00:00:00',
			'revoked_at'          => null,
		);
		return new SignedDevice( $id, $token, $key, (string) $db->devices[ $id ]['platform'] );
	}

	/**
	 * A request signed as the apps sign it. `$body` is the exact text the
	 * client sends: null for no body at all.
	 *
	 * @param array<string,string> $query
	 */
	public static function signed( SignedDevice $device, string $method, string $route, ?string $body = null, array $query = array() ): WP_REST_Request {
		$timestamp = (string) time();
		$nonce     = 'routeharnessnonce' . str_pad( (string) ++self::$nonce, 10, '0', STR_PAD_LEFT );
		$signature = '';
		openssl_sign( Mobile::canonical_request( $method, $route, $query, (string) $body, $timestamp, $nonce, $device->token ), $signature, $device->key, OPENSSL_ALGO_SHA256 );
		$request = self::request( $method, $route, $body, $query );
		$request->set_header( 'authorization', 'Bearer ' . $device->token );
		$request->set_header( 'x-clm-device-id', $device->id );
		$request->set_header( 'x-clm-timestamp', $timestamp );
		$request->set_header( 'x-clm-nonce', $nonce );
		$request->set_header( 'x-clm-signature', rtrim( strtr( base64_encode( $signature ), '+/', '-_' ), '=' ) );
		if ( 'web' === $device->platform ) {
			// What Safari adds to the web app's own fetch().
			$request->set_header( 'sec-fetch-site', 'same-origin' );
			$request->set_header( 'origin', rtrim( home_url( '/' ), '/' ) );
		}
		return $request;
	}

	/**
	 * A request without device credentials: a signed-in browser's, or nobody's.
	 *
	 * @param array<string,string> $query
	 */
	public static function request( string $method, string $route, ?string $body = null, array $query = array() ): WP_REST_Request {
		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( $query );
		if ( null !== $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( $body );
		}
		return $request;
	}

	/** Answer one request through the registered route, as WordPress would. */
	public static function dispatch( WP_REST_Request $request ): RouteAnswer {
		$matched = null;
		foreach ( (array) ( $GLOBALS['clm_test_registered_rest_routes'] ?? array() ) as $route ) {
			$args    = (array) ( $route['args'] ?? array() );
			$methods = $args['methods'] ?? '';
			$methods = is_array( $methods ) ? $methods : (array) preg_split( '/[\s,|]+/', (string) $methods, -1, PREG_SPLIT_NO_EMPTY );
			if ( ! in_array( $request->get_method(), array_map( 'strtoupper', array_map( 'strval', $methods ) ), true ) ) {
				continue;
			}
			if ( 1 === preg_match( '#^/' . $route['namespace'] . $route['route'] . '$#', $request->get_route(), $parts ) ) {
				$matched = $args;
				foreach ( $parts as $name => $value ) {
					if ( is_string( $name ) ) {
						$request[ $name ] = $value;
					}
				}
				break;
			}
		}
		if ( null === $matched ) {
			return new RouteAnswer( 404, null, 'rest_no_route', 'No route was found matching the URL and request method.', array(), '' );
		}
		foreach ( (array) ( $matched['args'] ?? array() ) as $name => $schema ) {
			$value = $request->get_param( (string) $name );
			if ( null === $value ) {
				if ( true === ( $schema['required'] ?? false ) ) {
					return new RouteAnswer( 400, null, 'rest_missing_callback_param', 'Missing parameter(s): ' . $name, array(), '' );
				}
				continue;
			}
			if ( is_callable( $schema['validate_callback'] ?? null ) && true !== $schema['validate_callback']( $value, $request, (string) $name ) ) {
				return new RouteAnswer( 400, null, 'rest_invalid_param', 'Invalid parameter(s): ' . $name, array(), '' );
			}
		}
		$allowed = $matched['permission_callback']( $request );
		if ( $allowed instanceof WP_Error ) {
			return self::error( $allowed );
		}
		if ( true !== $allowed ) {
			return new RouteAnswer( 403, null, 'rest_forbidden', 'Sorry, you are not allowed to do that.', array(), '' );
		}
		$result = $matched['callback']( $request );
		if ( $result instanceof WP_Error ) {
			return self::error( $result );
		}
		$response = rest_ensure_response( $result );
		ob_start();
		try {
			$served = Mobile::remove_mobile_cors_headers( false, $response, $request, null );
		} finally {
			$bytes = (string) ob_get_clean();
		}
		$data    = ( new ReflectionProperty( WP_REST_Response::class, 'data' ) )->getValue( $response );
		$headers = ( new ReflectionProperty( WP_REST_Response::class, 'headers' ) )->getValue( $response );
		// What the client parses: the answer after it has been through JSON.
		$json = $served ? null : json_decode( (string) json_encode( $data, JSON_THROW_ON_ERROR ), true, 64, JSON_THROW_ON_ERROR );
		return new RouteAnswer( $response->get_status(), $json, '', '', $headers, $served ? $bytes : '' );
	}

	private static function error( WP_Error $error ): RouteAnswer {
		$data = $error->get_error_data();
		return new RouteAnswer( (int) ( is_array( $data ) ? ( $data['status'] ?? 500 ) : 500 ), null, $error->get_error_code(), $error->get_error_message(), array(), '' );
	}
}
