<?php
/**
 * Unit tests for Hall Bridge admin REST endpoints and WordPress admin UI.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace {
	if ( ! class_exists( 'WP_REST_Response' ) ) {
		/** Minimal REST response stub for running this test file directly. */
		class WP_REST_Response {
			/**
			 * Response headers map.
			 *
			 * @var array<string,string>
			 */
			private array $headers = array();

			/**
			 * Create a REST response.
			 *
			 * @param mixed $data   Response payload.
			 * @param int   $status HTTP status code.
			 */
			public function __construct( private mixed $data = null, private int $status = 200 ) {}

			/** Return response payload. */
			public function get_data(): mixed {
				return $this->data;
			}

			/** Return HTTP status code. */
			public function get_status(): int {
				return $this->status;
			}

			/**
			 * Set a response header.
			 *
			 * @param string $name  Header name.
			 * @param string $value Header value.
			 */
			public function header( string $name, string $value ): void {
				$this->headers[ $name ] = $value;
			}
		}
	}

	if ( ! function_exists( 'register_rest_route' ) ) {
		/**
		 * Capture registered REST routes in a test global.
		 *
		 * @param string              $route_namespace REST namespace.
		 * @param string              $route           Route regex.
		 * @param array<string,mixed> $args            Route arguments.
		 */
		function register_rest_route( string $route_namespace, string $route, array $args = array() ): bool {
			if ( ! isset( $GLOBALS['clm_test_registered_rest_routes'] ) || ! is_array( $GLOBALS['clm_test_registered_rest_routes'] ) ) {
				$GLOBALS['clm_test_registered_rest_routes'] = array();
			}
			$GLOBALS['clm_test_registered_rest_routes'][] = array(
				'namespace' => $route_namespace,
				'route'     => $route,
				'args'      => $args,
			);
			return true;
		}
	}

	if ( ! function_exists( 'esc_url' ) ) {
		/**
		 * Minimal esc_url stub for unit tests.
		 *
		 * @param string $url URL string.
		 */
		function esc_url( string $url ): string {
			return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
		}
	}

	if ( ! function_exists( 'esc_textarea' ) ) {
		/**
		 * Minimal esc_textarea stub for unit tests.
		 *
		 * @param string $text Raw text.
		 */
		function esc_textarea( string $text ): string {
			return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
		}
	}

	if ( ! function_exists( 'esc_attr_e' ) ) {
		/**
		 * Minimal esc_attr_e stub for unit tests.
		 *
		 * @param string $text   Raw text.
		 * @param string $domain Text domain.
		 */
		function esc_attr_e( string $text, string $domain = 'default' ): void {
			unset( $domain );
			echo esc_attr( $text );
		}
	}

	if ( ! function_exists( 'wp_nonce_field' ) ) {
		/**
		 * Minimal wp_nonce_field stub for unit tests.
		 *
		 * @param int|string $action  Nonce action.
		 * @param string     $name    Field name.
		 * @param bool       $referer Unused.
		 * @param bool       $display Echo field when true.
		 */
		function wp_nonce_field( int|string $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
			unset( $referer );
			$html = '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( 'nonce-' . (string) $action ) . '" />';
			if ( $display ) {
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub outputs escaped attributes.
			}
			return $html;
		}
	}
}

namespace CLM\OverseerSuite\Tests {

	use CLM\OverseerSuite\Admin;
	use CLM\OverseerSuite\Capabilities;
	use CLM\OverseerSuite\Hall_Bridge;
	use CLM\OverseerSuite\Rest\Hall_Bridge_Admin_Routes;
	use PHPUnit\Framework\TestCase;

	/** Minimal WP_REST_Request subclass supporting JSON bodies and route params. */
	final class HallBridgeAdminRequest extends \WP_REST_Request {
		/**
		 * Extra route parameters.
		 *
		 * @var array<string,mixed>
		 */
		private array $extra_params = array();

		/**
		 * Set a route or query parameter for testing.
		 *
		 * @param string $key   Parameter name.
		 * @param mixed  $value Parameter value.
		 */
		public function set_test_param( string $key, mixed $value ): void {
			$this->extra_params[ $key ] = $value;
		}

		/**
		 * Return a route/query parameter.
		 *
		 * @param string $key Parameter name.
		 */
		public function get_param( string $key ): mixed {
			if ( array_key_exists( $key, $this->extra_params ) ) {
				return $this->extra_params[ $key ];
			}
			return parent::get_param( $key );
		}

		/** Decode the raw request body as JSON. */
		public function get_json_params(): mixed {
			$raw = $this->get_body();
			if ( '' === $raw ) {
				return null;
			}
			$decoded = json_decode( $raw, true );
			return JSON_ERROR_NONE === json_last_error() ? $decoded : null;
		}
	}

	/** Minimal $wpdb stub capturing audit log inserts and serving active group scope queries. */
	final class HallBridgeAdminWpdb {
		/**
		 * WordPress table prefix.
		 *
		 * @var string
		 */
		public string $prefix = 'wp_';

		/**
		 * Last database error string.
		 *
		 * @var string
		 */
		public string $last_error = '';

		/**
		 * Last auto-increment insert ID.
		 *
		 * @var int
		 */
		public int $insert_id = 0;

		/**
		 * Captured insert rows.
		 *
		 * @var list<array{table:string,data:array<string,mixed>}>
		 */
		public array $inserts = array();

		/**
		 * Record an insert call.
		 *
		 * @param string              $table  Table name.
		 * @param array<string,mixed> $data   Row data.
		 * @param mixed               $format Formats.
		 */
		public function insert( string $table, array $data, mixed $format = null ): int {
			unset( $format );
			++$this->insert_id;
			$this->inserts[] = array(
				'table' => $table,
				'data'  => $data,
			);
			return 1;
		}

		/**
		 * Interpolate basic %i and %d placeholders for scope queries.
		 *
		 * @param string $query   Query template.
		 * @param mixed  ...$args Query args.
		 */
		public function prepare( string $query, mixed ...$args ): string {
			$index = 0;
			return (string) preg_replace_callback(
				'/%[ids]/',
				static function () use ( &$index, $args ): string {
					$value = $args[ $index ] ?? '';
					++$index;
					return is_scalar( $value ) ? (string) $value : '';
				},
				$query
			);
		}

		/**
		 * Return empty rows for any lookup query.
		 *
		 * @param string $query  SQL string.
		 * @param string $output Output mode.
		 * @return list<array<string,mixed>>
		 */
		public function get_results( string $query, string $output = ARRAY_A ): array {
			unset( $query, $output );
			return array();
		}

		/**
		 * Return null for single-row lookups.
		 *
		 * @param string $query  SQL string.
		 * @param string $output Output mode.
		 */
		public function get_row( string $query, string $output = ARRAY_A ): mixed {
			unset( $query, $output );
			return null;
		}

		/**
		 * Return null for scalar lookups.
		 *
		 * @param string $query SQL string.
		 */
		public function get_var( string $query ): mixed {
			unset( $query );
			return null;
		}

		/**
		 * Return active group scope [1] for authorized admin user 7.
		 *
		 * @param string $query SQL string.
		 * @return list<int>
		 */
		public function get_col( string $query ): array {
			if ( str_contains( $query, 'overseer_groups' ) ) {
				return str_contains( $query, 'user_id = 7' ) ? array( 1 ) : array();
			}
			if ( str_contains( $query, 'groups' ) ) {
				return array( 1 );
			}
			return array();
		}
	}

	/** Unit tests for Hall_Bridge_Admin_Routes and Admin Hall Bridge tab. */
	final class HallBridgeAdminTest extends TestCase {
		/**
		 * Saved globals restored in tearDown.
		 *
		 * @var array<string,array{exists:bool,value:mixed}>
		 */
		private array $previous_globals = array();

		/**
		 * Global keys mutated by this test class.
		 *
		 * @var list<string>
		 */
		private const MUTATED_GLOBALS = array(
			'wpdb',
			'clm_test_options',
			'clm_test_option_write_failure',
			'clm_test_filters',
			'clm_test_home_url',
			'clm_test_site_url',
			'clm_test_rest_url',
			'clm_test_rest_url_exact',
			'clm_test_registered_rest_routes',
			'clm_test_now',
			'clm_test_ssl',
			'clm_test_current_user_id',
			'clm_test_users',
			'clm_test_user_can_overrides',
			'clm_test_transients',
			'clm_test_congregation_profile',
		);

		/** Fake wpdb instance for asserting audit log writes. */
		private HallBridgeAdminWpdb $fake_wpdb;

		/** Set up clean isolated WordPress globals before each test. */
		protected function setUp(): void {
			parent::setUp();
			$this->previous_globals = array();
			foreach ( self::MUTATED_GLOBALS as $key ) {
				$this->previous_globals[ $key ] = array(
					'exists' => array_key_exists( $key, $GLOBALS ),
					'value'  => $GLOBALS[ $key ] ?? null,
				);
			}

			$this->fake_wpdb                           = new HallBridgeAdminWpdb();
			$GLOBALS['wpdb']                           = $this->fake_wpdb;
			$GLOBALS['clm_test_options']               = array(
				'clm_overseer_suite_site_uuid' => '123e4567-e89b-42d3-a456-426614174000',
			);
			$GLOBALS['clm_test_option_write_failure']  = false;
			$GLOBALS['clm_test_filters']               = array();
			$GLOBALS['clm_test_home_url']              = 'https://riverside.example.org';
			$GLOBALS['clm_test_site_url']              = 'https://riverside.example.org';
			$GLOBALS['clm_test_registered_rest_routes']           = array();
			$GLOBALS['clm_test_now']                   = '2030-01-01 12:00:00';
			$GLOBALS['clm_test_ssl']                   = true;
			$GLOBALS['clm_test_transients']            = array();
			$GLOBALS['clm_test_user_can_overrides']    = array();
			$GLOBALS['clm_test_current_user_id']       = 7;
			$GLOBALS['clm_test_users']                 = array(
				7 => new \WP_User(
					7,
					array( 'clm_coordinator' ),
					array(
						Capabilities::MANAGE_SECURITY => true,
						Capabilities::ACCESS_CONSOLE  => true,
					)
				),
				8 => new \WP_User(
					8,
					array( 'subscriber' ),
					array(
						Capabilities::ACCESS_CONSOLE => true,
					)
				),
			);
			$GLOBALS['clm_test_congregation_profile']  = array(
				'congregationName'  => 'Riverside',
				'hallCongregations' => array(
					array(
						'id'   => 1,
						'name' => 'Lakeside',
					),
					array(
						'id'   => 2,
						'name' => 'Oakridge',
					),
				),
			);
			$GLOBALS['clm_test_options']['clm_overseer_suite_congregation_profile'] = $GLOBALS['clm_test_congregation_profile'];
			unset( $GLOBALS['clm_test_rest_url'], $GLOBALS['clm_test_rest_url_exact'] );
			$this->reset_access_cache();
		}

		/** Restore all mutated globals after each test. */
		protected function tearDown(): void {
			$this->reset_access_cache();
			foreach ( self::MUTATED_GLOBALS as $key ) {
				$saved = $this->previous_globals[ $key ] ?? null;
				if ( is_array( $saved ) && $saved['exists'] ) {
					$GLOBALS[ $key ] = $saved['value'];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
			parent::tearDown();
		}

		/** Clear static Access group-scope cache between tests. */
		private function reset_access_cache(): void {
			$ref = new \ReflectionClass( \CLM\OverseerSuite\Access::class );
			if ( $ref->hasProperty( 'group_cache' ) ) {
				$prop = $ref->getProperty( 'group_cache' );
				$prop->setValue( null, array() );
			}
		}

		/**
		 * Seed a valid paired peer with a secret that must never leak.
		 *
		 * @param string $peer_id Peer identifier.
		 * @param string $secret  Shared secret string.
		 */
		private function seed_peer( string $peer_id = 'lakeside-south', string $secret = 'super-secret-value-never-leak-123456' ): void {
			$saved = Hall_Bridge::save_peers(
				array(
					$peer_id => array(
						'peerId'         => $peer_id,
						'name'           => 'Lakeside South',
						'role'           => 'partner',
						'platform'       => 'spacefast',
						'hallUid'        => 'hall_riverside',
						'congregationId' => null,
						'baseUrl'        => 'https://lakeside.example.org/clm-hall-bridge/v1',
						'secret'         => $secret,
						'pairedAt'       => '2030-01-01T10:00:00Z',
						'revokedAt'      => null,
					),
				)
			);
			$this->assertTrue( $saved );
		}

		/**
		 * Extract response payload array from WP_REST_Response.
		 *
		 * @param \WP_REST_Response $response REST response.
		 * @return array<string,mixed>
		 */
		private function response_data( \WP_REST_Response $response ): array {
			$ref  = new \ReflectionObject( $response );
			$prop = $ref->getProperty( 'data' );
			$data = $prop->getValue( $response );
			return is_array( $data ) ? $data : array();
		}

		/** Unauthorized users must be rejected with HTTP 403 and authorized users allowed. */
		public function test_routes_reject_unauthorized_user_with_403(): void {
			Hall_Bridge_Admin_Routes::routes();
			$this->assertCount( 4, $GLOBALS['clm_test_registered_rest_routes'] );

			$GLOBALS['clm_test_current_user_id'] = 8;
			foreach ( $GLOBALS['clm_test_registered_rest_routes'] as $route ) {
				$cb     = $route['args']['permission_callback'];
				$result = $cb( new HallBridgeAdminRequest( 'GET' ) );
				$this->assertInstanceOf( \WP_Error::class, $result );
				$error_data = $result->get_error_data();
				$this->assertIsArray( $error_data );
				$this->assertSame( 403, $error_data['status'] );
			}

			$this->reset_access_cache();
			$GLOBALS['clm_test_current_user_id'] = 7;
			foreach ( $GLOBALS['clm_test_registered_rest_routes'] as $route ) {
				$cb = $route['args']['permission_callback'];
				$this->assertTrue( $cb( new HallBridgeAdminRequest( 'GET' ) ) );
			}
		}

		/** GET /hall-bridge/peers returns peer metadata without secret or raw pairing token. */
		public function test_list_peers_strips_secret_and_pairing_token(): void {
			$this->seed_peer();
			$pairing = Hall_Bridge::create_pairing_code( 'Riverside Hall', 'riverside' );

			$response = Hall_Bridge_Admin_Routes::list_peers( new HallBridgeAdminRequest( 'GET' ) );
			$this->assertSame( 200, $response->get_status() );
			$data = $this->response_data( $response );

			$this->assertCount( 1, $data['peers'] );
			$peer = $data['peers'][0];
			$this->assertSame( 'lakeside-south', $peer['peerId'] );
			$this->assertArrayNotHasKey( 'secret', $peer );
			$this->assertStringNotContainsString( 'super-secret-value-never-leak-123456', (string) wp_json_encode( $data ) );

			$this->assertIsArray( $data['pairing'] );
			$this->assertArrayNotHasKey( 'token', $data['pairing'] );
			$this->assertArrayNotHasKey( 'tokenHash', $data['pairing'] );
			$this->assertStringNotContainsString( $pairing['token'], (string) wp_json_encode( $data ) );

			$this->assertCount( 2, $data['congregations'] );
			$this->assertSame( 1, $data['congregations'][0]['id'] );
			$this->assertSame( 'Lakeside', $data['congregations'][0]['name'] );
		}

		/** GET /hall-bridge/peers returns 503 on corrupt store without wiping data. */
		public function test_list_peers_returns_503_on_corrupt_store(): void {
			$corrupt = 'not-valid-ciphertext';
			$GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] = $corrupt;

			$response = Hall_Bridge_Admin_Routes::list_peers( new HallBridgeAdminRequest( 'GET' ) );
			$this->assertSame( 503, $response->get_status() );
			$data = $this->response_data( $response );
			$this->assertSame( 'clm_bridge_unavailable', $data['error'] );
			$this->assertSame( $corrupt, $GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] );
		}

		/** POST /hall-bridge/pairing-code generates payload and logs audit event without leaking token. */
		public function test_create_pairing_code_audits_without_leaking_token(): void {
			$request = new HallBridgeAdminRequest( 'POST' );
			$request->set_body( (string) wp_json_encode( array( 'hallName' => 'Riverside Hall', 'hostPeerId' => 'riverside' ) ) );

			$response = Hall_Bridge_Admin_Routes::create_pairing_code( $request );
			$this->assertSame( 200, $response->get_status() );
			$data = $this->response_data( $response );

			$this->assertNotEmpty( $data['token'] );
			$this->assertNotEmpty( $data['pairingPayload'] );
			$this->assertNotEmpty( $this->fake_wpdb->inserts );

			$audit_json = (string) wp_json_encode( $this->fake_wpdb->inserts );
			$this->assertStringContainsString( 'hall_bridge_pairing_created', $audit_json );
			$this->assertStringNotContainsString( $data['token'], $audit_json );
		}

		/** POST /hall-bridge/peers/{id}/congregation links valid ID and rejects invalid peer/congregation IDs. */
		public function test_link_peer_congregation_validates_and_persists(): void {
			$this->seed_peer();

			$invalid_cong = new HallBridgeAdminRequest( 'POST' );
			$invalid_cong->set_test_param( 'peer_id', 'lakeside-south' );
			$invalid_cong->set_body( (string) wp_json_encode( array( 'congregationId' => 999 ) ) );
			$this->assertSame( 400, Hall_Bridge_Admin_Routes::link_peer_congregation( $invalid_cong )->get_status() );

			$missing_peer = new HallBridgeAdminRequest( 'POST' );
			$missing_peer->set_test_param( 'peer_id', 'unknown-peer' );
			$missing_peer->set_body( (string) wp_json_encode( array( 'congregationId' => 1 ) ) );
			$this->assertSame( 404, Hall_Bridge_Admin_Routes::link_peer_congregation( $missing_peer )->get_status() );

			$valid = new HallBridgeAdminRequest( 'POST' );
			$valid->set_test_param( 'peer_id', 'lakeside-south' );
			$valid->set_body( (string) wp_json_encode( array( 'congregationId' => 1 ) ) );
			$response = Hall_Bridge_Admin_Routes::link_peer_congregation( $valid );
			$this->assertSame( 200, $response->get_status() );

			$peers = Hall_Bridge::load_peers();
			$this->assertSame( 1, $peers['lakeside-south']['congregationId'] );
		}

		/** POST /hall-bridge/peers/{id}/disconnect revokes peer, returns 404 for unknown, and 503 for corrupt store. */
		public function test_disconnect_peer_statuses(): void {
			$this->seed_peer();

			$unknown = new HallBridgeAdminRequest( 'POST' );
			$unknown->set_test_param( 'peer_id', 'missing-peer' );
			$this->assertSame( 404, Hall_Bridge_Admin_Routes::disconnect_peer( $unknown )->get_status() );

			$ok = new HallBridgeAdminRequest( 'POST' );
			$ok->set_test_param( 'peer_id', 'lakeside-south' );
			$response = Hall_Bridge_Admin_Routes::disconnect_peer( $ok );
			$this->assertSame( 200, $response->get_status() );
			$peers = Hall_Bridge::load_peers();
			$this->assertNotEmpty( $peers['lakeside-south']['revokedAt'] );

			$GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] = 'corrupt-data';
			$this->assertSame( 503, Hall_Bridge_Admin_Routes::disconnect_peer( $ok )->get_status() );
			$this->assertSame( 'corrupt-data', $GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] );
		}

		/** Admin UI renders hall-bridge tab cleanly without leaking secrets and handles corrupt store gracefully. */
		public function test_admin_renders_hall_bridge_screen_and_corrupt_notice(): void {
			$this->seed_peer();

			ob_start();
			try {
				Admin::render_hall_bridge_screen();
				$html = (string) ob_get_contents();
			} finally {
				ob_end_clean();
			}

			$this->assertStringContainsString( 'Hall Bridge', $html );
			$this->assertStringContainsString( 'lakeside-south', $html );
			$this->assertStringContainsString( 'Lakeside South', $html );
			$this->assertStringContainsString( 'Lakeside', $html );
			$this->assertStringContainsString( 'Disconnect', $html );
			$this->assertStringNotContainsString( 'super-secret-value-never-leak-123456', $html );

			$GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] = 'corrupt-store-bytes';
			ob_start();
			try {
				Admin::render_hall_bridge_screen();
				$error_html = (string) ob_get_contents();
			} finally {
				ob_end_clean();
			}

			$this->assertStringContainsString( 'could not be read', $error_html );
			$this->assertStringContainsString( 'not been modified or cleared', $error_html );
			$this->assertSame( 'corrupt-store-bytes', $GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] );
		}
	}
}
