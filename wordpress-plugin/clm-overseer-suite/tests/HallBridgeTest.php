<?php
/**
 * Unit tests for Hall_Bridge and Hall_Bridge_Routes (clm-hall-bridge/v1).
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

			/** Return HTTP status code. */
			public function get_status(): int {
				return $this->status;
			}

			/**
			 * Update HTTP status code.
			 *
			 * @param int $status HTTP status code.
			 */
			public function set_status( int $status ): void {
				$this->status = $status;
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
}

namespace CLM\OverseerSuite\Tests {

	use CLM\OverseerSuite\Crypto;
	use CLM\OverseerSuite\Hall_Bridge;
	use CLM\OverseerSuite\Rest\Hall_Bridge_Routes;
	use PHPUnit\Framework\TestCase;

	/** Minimal WP_REST_Request subclass supporting get_json_params(). */
	final class HallBridgeJsonRequest extends \WP_REST_Request {
		/** Decode the raw request body as a JSON array/object. */
		public function get_json_params(): mixed {
			$raw = $this->get_body();
			if ( '' === $raw ) {
				return null;
			}
			$decoded = json_decode( $raw, true );
			return JSON_ERROR_NONE === json_last_error() ? $decoded : null;
		}
	}

	/** Unit and route tests for Hall Bridge (clm-hall-bridge/v1). */
	final class HallBridgeTest extends TestCase {
		/**
		 * Saved test globals for restoration in tearDown.
		 *
		 * @var array<string,mixed>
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
			'clm_test_now',
			'clm_test_congregation_profile',
		);

		/** Reset WordPress option, filter, and URL test globals before each test. */
		protected function setUp(): void {
			parent::setUp();
			$this->previous_globals = array();
			foreach ( self::MUTATED_GLOBALS as $key ) {
				$this->previous_globals[ $key ] = array(
					'exists' => array_key_exists( $key, $GLOBALS ),
					'value'  => $GLOBALS[ $key ] ?? null,
				);
			}
			$GLOBALS['clm_test_options']              = array(
				'clm_overseer_suite_site_uuid' => '123e4567-e89b-42d3-a456-426614174000',
			);
			$GLOBALS['clm_test_option_write_failure'] = false;
			$GLOBALS['clm_test_filters']              = array();
			$GLOBALS['clm_test_home_url']             = 'https://riverside.example.org';
			$GLOBALS['clm_test_site_url']             = 'https://riverside.example.org';
			unset( $GLOBALS['clm_test_rest_url'], $GLOBALS['clm_test_rest_url_exact'] );
			$GLOBALS['clm_test_now']                  = '2026-12-28 12:00:00';
			$GLOBALS['clm_test_congregation_profile'] = array(
				'congregationName'  => 'Riverside',
				'hallCongregations' => array(
					array(
						'id'   => 2,
						'name' => 'Lakeside',
					),
					array(
						'id'   => 3,
						'name' => 'Pinehurst',
					),
				),
			);
		}

		/** Restore wpdb and clean up test globals after each test. */
		protected function tearDown(): void {
			foreach ( $this->previous_globals as $key => $entry ) {
				if ( $entry['exists'] ) {
					$GLOBALS[ $key ] = $entry['value'];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
			$this->previous_globals = array();
			parent::tearDown();
		}

		/** Extract payload array from WP_REST_Response regardless of stub variant. */
		private function response_data( \WP_REST_Response $response ): array {
			if ( method_exists( $response, 'get_data' ) ) {
				$data = $response->get_data();
				return is_array( $data ) ? $data : array();
			}
			$ref = new \ReflectionProperty( \WP_REST_Response::class, 'data' );
			$val = $ref->getValue( $response );
			return is_array( $val ) ? $val : array();
		}

		/** Build a signed JSON REST request using canonical headers. */
		private function signed_request(
			string $method,
			string $route_path,
			string $peer_id,
			string $secret,
			string $body = '',
			?string $nonce = null,
			array $query_params = array()
		): HallBridgeJsonRequest {
			$ts     = (string) time();
			$nonce  = $nonce ?? 'nonce-' . bin2hex( random_bytes( 12 ) );
			$pq     = Hall_Bridge::build_path_and_query( $route_path, $query_params );
			$sig    = Hall_Bridge::sign_request( $secret, $method, $pq, $ts, $nonce, $body );
			$req    = new HallBridgeJsonRequest( $method, $route_path );
			$req->set_body( $body );
			$req->set_query_params( $query_params );
			$req->set_header( 'X-CLM-Bridge-Version', (string) Hall_Bridge::VERSION );
			$req->set_header( 'X-CLM-Bridge-Peer', $peer_id );
			$req->set_header( 'X-CLM-Bridge-Timestamp', $ts );
			$req->set_header( 'X-CLM-Bridge-Nonce', $nonce );
			$req->set_header( 'X-CLM-Bridge-Signature', $sig );
			return $req;
		}

		/** Build a pair/complete POST request. */
		private function pair_request( array $payload ): HallBridgeJsonRequest {
			$req = new HallBridgeJsonRequest( 'POST', '/clm-hall-bridge/v1/pair/complete' );
			$req->set_body( (string) wp_json_encode( $payload ) );
			return $req;
		}

		/** Test peer ID format validation. */
		public function test_validates_peer_ids(): void {
			self::assertTrue( Hall_Bridge::is_valid_peer_id( 'riverside' ) );
			self::assertTrue( Hall_Bridge::is_valid_peer_id( 'lakeside-south' ) );
			self::assertFalse( Hall_Bridge::is_valid_peer_id( 'A' ) );
			self::assertFalse( Hall_Bridge::is_valid_peer_id( 'UpperCase' ) );
			self::assertFalse( Hall_Bridge::is_valid_peer_id( '../escape' ) );
		}

		/** Test canonical sorted query string construction. */
		public function test_builds_sorted_path_and_query(): void {
			self::assertSame(
				'/clm-hall-bridge/v1/changes?limit=50&since=2026-12-28T00%3A00%3A00Z',
				Hall_Bridge::build_path_and_query(
					'/clm-hall-bridge/v1/changes',
					array(
						'since' => '2026-12-28T00:00:00Z',
						'limit' => '50',
					)
				)
			);
		}

		/** Test HMAC-SHA256 signing and constant-time verification. */
		public function test_signs_and_verifies_canonical_hmac_sha256(): void {
			$secret = 'bridge-secret-value-for-test';
			$path   = '/clm-hall-bridge/v1/sync/push';
			$ts     = '1766935800';
			$nonce  = 'nonce-1234567890abcdef';
			$body   = '{"hallUid":"hall_riverside_001","hallDuties":[]}';

			$sig = Hall_Bridge::sign_request( $secret, 'POST', $path, $ts, $nonce, $body );
			self::assertTrue( Hall_Bridge::verify_signature( $secret, 'post', $path, $ts, $nonce, $body, $sig ) );
			self::assertFalse( Hall_Bridge::verify_signature( $secret, 'POST', $path, $ts, $nonce, $body . ' ', $sig ) );
			self::assertFalse( Hall_Bridge::verify_signature( 'wrong-secret', 'POST', $path, $ts, $nonce, $body, $sig ) );
			self::assertFalse( Hall_Bridge::verify_signature( $secret, 'POST', $path, $ts, $nonce, $body, 'not-hex' ) );
		}

		/** Test timestamp skew enforcement window. */
		public function test_enforces_timestamp_skew_window(): void {
			$now = 1766935800;
			self::assertTrue( Hall_Bridge::is_timestamp_fresh( '1766935800', $now ) );
			self::assertTrue( Hall_Bridge::is_timestamp_fresh( '1766936100', $now ) );
			self::assertTrue( Hall_Bridge::is_timestamp_fresh( '1766935500', $now ) );
			self::assertFalse( Hall_Bridge::is_timestamp_fresh( '1766936101', $now ) );
			self::assertFalse( Hall_Bridge::is_timestamp_fresh( '1766935499', $now ) );
		}

		/** Test zero-PII checklist sanitization and deterministic merge tie-breaking. */
		public function test_sanitizes_checklist_state_and_merges_deterministically(): void {
			$sanitized = Hall_Bridge::sanitize_checklist_state(
				array(
					's1-i1' => array(
						'status'        => 'done',
						'updatedAt'     => '2026-12-28T11:20:00Z',
						'participantId' => 'p-secret-123',
					),
					's1-i2' => array(
						'status'    => 'invalid',
						'updatedAt' => '2026-12-28T11:20:00Z',
					),
				)
			);
			self::assertSame(
				array(
					's1-i1' => array(
						'status'    => 'done',
						'updatedAt' => '2026-12-28T11:20:00Z',
					),
				),
				$sanitized
			);

			$base = array(
				's1-i1' => array(
					'status'    => 'na',
					'updatedAt' => '2026-12-28T10:00:00Z',
				),
			);
			$tie  = Hall_Bridge::merge_checklist_item( $base, 's1-i1', 'done', '2026-12-28T10:00:00Z' );
			self::assertTrue( $tie['changed'] );
			self::assertSame( 'done', $tie['state']['s1-i1']['status'] );
		}

		/** Problem #1: reject pairing when partnerPeerId matches hostPeerId. */
		public function test_pair_complete_rejects_host_peer_id_conflict(): void {
			$pairing = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
			$resp    = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'         => $pairing['token'],
						'partnerPeerId' => 'riverside',
						'partnerName'   => 'Impostor',
					)
				)
			);
			self::assertSame( 409, $resp->get_status() );
			self::assertSame( 'clm_bridge_peer_conflict', $this->response_data( $resp )['error'] );
			self::assertNotNull( Hall_Bridge::load_pairing() );
		}

		/** Problem #1: reject replacing an active partner peer. */
		public function test_pair_complete_rejects_active_partner_conflict(): void {
			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'         => 'lakeside-south',
						'name'           => 'Lakeside South',
						'role'           => 'partner',
						'platform'       => 'spacefast',
						'hallUid'        => 'hall_riverside',
						'congregationId' => 2,
						'baseUrl'        => null,
						'secret'         => 'original-active-secret-value-0001',
						'pairedAt'       => '2026-12-01T10:00:00Z',
						'revokedAt'      => null,
					),
				)
			);

			$pairing = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
			$resp    = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'         => $pairing['token'],
						'partnerPeerId' => 'lakeside-south',
						'partnerName'   => 'Hijacker',
					)
				)
			);
			self::assertSame( 409, $resp->get_status() );
			self::assertSame( 'clm_bridge_peer_conflict', $this->response_data( $resp )['error'] );
			self::assertSame( 'original-active-secret-value-0001', Hall_Bridge::load_peers()['lakeside-south']['secret'] );
		}

		/** Problem #1: reject re-pairing revoked peer when role or hallUid differs. */
		public function test_pair_complete_rejects_different_role_or_hall_conflict(): void {
			Hall_Bridge::save_peers(
				array(
					'lakeside-east' => array(
						'peerId'    => 'lakeside-east',
						'name'      => 'Lakeside East',
						'role'      => 'host',
						'platform'  => 'wordpress',
						'hallUid'   => 'hall_riverside',
						'secret'    => 'old-secret-1',
						'revokedAt' => '2026-12-01T10:00:00Z',
					),
					'lakeside-west' => array(
						'peerId'    => 'lakeside-west',
						'name'      => 'Lakeside West',
						'role'      => 'partner',
						'platform'  => 'spacefast',
						'hallUid'   => 'hall_other',
						'secret'    => 'old-secret-2',
						'revokedAt' => '2026-12-01T10:00:00Z',
					),
				)
			);

			$pairing = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
			$r1      = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'         => $pairing['token'],
						'partnerPeerId' => 'lakeside-east',
						'partnerName'   => 'Lakeside East',
					)
				)
			);
			self::assertSame( 409, $r1->get_status() );

			$r2 = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'         => $pairing['token'],
						'partnerPeerId' => 'lakeside-west',
						'partnerName'   => 'Lakeside West',
					)
				)
			);
			self::assertSame( 409, $r2->get_status() );
		}

		/** Problem #1: allow re-pairing a revoked partner belonging to the same hall. */
		public function test_pair_complete_allows_repair_of_revoked_same_hall_partner(): void {
			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'    => 'lakeside-south',
						'name'      => 'Lakeside South',
						'role'      => 'partner',
						'platform'  => 'spacefast',
						'hallUid'   => 'hall_riverside',
						'secret'    => 'revoked-secret-0001',
						'revokedAt' => '2026-12-10T10:00:00Z',
					),
				)
			);

			$pairing = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
			$resp    = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'          => $pairing['token'],
						'partnerPeerId'  => 'lakeside-south',
						'partnerName'    => 'Lakeside South',
						'congregationId' => 2,
						'partnerBaseUrl' => 'https://partner.example.org/clm-hall-bridge/v1',
					)
				)
			);
			self::assertSame( 200, $resp->get_status() );
			$data = $this->response_data( $resp );
			self::assertNotEmpty( $data['bridgeSecret'] );
			self::assertNotSame( 'revoked-secret-0001', $data['bridgeSecret'] );
			self::assertNull( Hall_Bridge::load_pairing() );
			$stored = Hall_Bridge::load_peers()['lakeside-south'];
			self::assertNull( $stored['revokedAt'] );
			self::assertSame( 2, $stored['congregationId'] );
		}

		/** Problem #3: sync_push fails closed with HTTP 501 when unhandled. */
		public function test_sync_push_returns_501_without_handler_filter(): void {
			$secret = 'partner-shared-secret-value-1234';
			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'    => 'lakeside-south',
						'name'      => 'Lakeside South',
						'role'      => 'partner',
						'platform'  => 'spacefast',
						'hallUid'   => 'hall_riverside',
						'secret'    => $secret,
						'revokedAt' => null,
					),
				)
			);

			$body = (string) wp_json_encode( array( 'hallUid' => 'hall_riverside' ) );
			$req  = $this->signed_request( 'POST', '/wp-json/clm-hall-bridge/v1/sync/push', 'lakeside-south', $secret, $body );
			$resp = Hall_Bridge_Routes::sync_push( $req );
			self::assertSame( 501, $resp->get_status() );
			self::assertSame( 'hall_bridge_sync_unavailable', $this->response_data( $resp )['error'] );
		}

		/** Problem #3: sync_push returns 200 or 409 when a filter handles the push. */
		public function test_sync_push_returns_200_and_409_when_filter_handles_push(): void {
			$secret = 'partner-shared-secret-value-5678';
			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'    => 'lakeside-south',
						'name'      => 'Lakeside South',
						'role'      => 'partner',
						'platform'  => 'spacefast',
						'hallUid'   => 'hall_riverside',
						'secret'    => $secret,
						'revokedAt' => null,
					),
				)
			);

			add_filter(
				'clm_hall_bridge_apply_push',
				static fn ( mixed $result, array $payload ): array => array(
					'applied'   => 1,
					'skipped'   => 0,
					'conflicts' => ! empty( $payload['forceConflict'] ) ? array( array( 'key' => 'a1' ) ) : array(),
					'watermark' => '2026-12-28T12:00:00Z',
				),
				10,
				3
			);

			$ok_body = (string) wp_json_encode( array( 'hallUid' => 'hall_riverside' ) );
			$ok_resp = Hall_Bridge_Routes::sync_push(
				$this->signed_request( 'POST', '/wp-json/clm-hall-bridge/v1/sync/push', 'lakeside-south', $secret, $ok_body )
			);
			self::assertSame( 200, $ok_resp->get_status() );
			self::assertSame( 1, $this->response_data( $ok_resp )['applied'] );

			$conflict_body = (string) wp_json_encode(
				array(
					'hallUid'       => 'hall_riverside',
					'forceConflict' => true,
				)
			);
			$conflict_resp = Hall_Bridge_Routes::sync_push(
				$this->signed_request( 'POST', '/wp-json/clm-hall-bridge/v1/sync/push', 'lakeside-south', $secret, $conflict_body )
			);
			self::assertSame( 409, $conflict_resp->get_status() );
		}

		/** Problem #4: empty stores return []/null; corrupt stores throw RuntimeException. */
		public function test_load_peers_and_load_pairing_throw_on_corrupt_store(): void {
			self::assertSame( array(), Hall_Bridge::load_peers() );
			self::assertNull( Hall_Bridge::load_pairing() );

			$GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] = 'not-valid-ciphertext';
			try {
				Hall_Bridge::load_peers();
				self::fail( 'Expected RuntimeException for corrupt peers ciphertext.' );
			} catch ( \RuntimeException ) {
				self::addToAssertionCount( 1 );
			}

			$GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] = Crypto::encrypt( '"scalar"', 'setting.private', Hall_Bridge::PEERS_SETTING_KEY, null );
			try {
				Hall_Bridge::load_peers();
				self::fail( 'Expected RuntimeException for non-array peers JSON.' );
			} catch ( \RuntimeException ) {
				self::addToAssertionCount( 1 );
			}

			$GLOBALS['clm_test_options'][ Hall_Bridge::PAIRING_SETTING_KEY ] = 'corrupt-pairing-ciphertext';
			try {
				Hall_Bridge::load_pairing();
				self::fail( 'Expected RuntimeException for corrupt pairing ciphertext.' );
			} catch ( \RuntimeException ) {
				self::addToAssertionCount( 1 );
			}
		}

		/** Problem #4: REST routes fail closed with 503 without overwriting corrupt peers. */
		public function test_rest_routes_fail_closed_with_503_on_corrupt_peer_store(): void {
			$pairing                                                        = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
			$GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] = 'corrupted-peers-blob';

			$pair_resp = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'         => $pairing['token'],
						'partnerPeerId' => 'lakeside-south',
						'partnerName'   => 'Lakeside South',
					)
				)
			);
			self::assertSame( 503, $pair_resp->get_status() );
			self::assertSame( 'clm_bridge_unavailable', $this->response_data( $pair_resp )['error'] );
			self::assertSame( 'corrupted-peers-blob', $GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] );
			self::assertNotNull( Hall_Bridge::load_pairing() );

			$snap_resp = Hall_Bridge_Routes::snapshot(
				$this->signed_request( 'GET', '/wp-json/clm-hall-bridge/v1/snapshot', 'lakeside-south', 'any-secret' )
			);
			self::assertSame( 503, $snap_resp->get_status() );
			self::assertSame( 'corrupted-peers-blob', $GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] );
		}

		/** Problem #5: failed save_peers() returns 503 and leaves pairing code unconsumed. */
		public function test_pair_complete_keeps_pairing_token_when_save_peers_fails(): void {
			$pairing                                   = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
			$GLOBALS['clm_test_option_write_failure'] = true;

			$resp = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'         => $pairing['token'],
						'partnerPeerId' => 'lakeside-south',
						'partnerName'   => 'Lakeside South',
					)
				)
			);
			self::assertSame( 503, $resp->get_status() );
			$data = $this->response_data( $resp );
			// Global option write failure fails closed during lock acquisition before peers or pairing are modified.
			self::assertSame( 'clm_bridge_unavailable', $data['error'] );
			self::assertArrayNotHasKey( 'bridgeSecret', $data );

			$GLOBALS['clm_test_option_write_failure'] = false;
			self::assertNotNull( Hall_Bridge::load_pairing() );
		}

		/** Problems #6 & #7: tombstones for cleared weeks, preserved DB updatedAt, and stable congregationId matching. */
		public function test_build_snapshot_emits_tombstones_and_matches_by_congregation_id(): void {
			$GLOBALS['wpdb'] = new class() {
				public string $prefix     = 'wp_';
				public string $options    = 'wp_options';
				public string $last_error = '';

				/** Pass query through untouched. */
				public function prepare( string $query, mixed ...$args ): string {
					unset( $args );
					return $query;
				}

				/** Return stub hall_duties rows for both plan() and updated_at lookup. */
				public function get_results( string $query, mixed $output = null ): array {
					unset( $output );
					if ( str_contains( $query, 'updated_at' ) ) {
						return array(
							array(
								'week_start' => '2026-12-28',
								'duty'       => 'cleaning',
								'updated_at' => '2026-12-20 09:15:30',
							),
						);
					}
					if ( str_contains( $query, 'SELECT week_start, duty, group_id, congregation_id' ) ) {
						return array(
							array(
								'week_start'      => '2026-12-28',
								'duty'            => 'cleaning',
								'group_id'        => null,
								'congregation_id' => 2,
							),
							array(
								'week_start'      => '2027-01-04',
								'duty'            => 'cleaning',
								'group_id'        => null,
								'congregation_id' => 3,
							),
						);
					}
					return array();
				}
			};

			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'         => 'lakeside-south',
						'name'           => 'Lakeside South',
						'role'           => 'partner',
						'platform'       => 'spacefast',
						'hallUid'        => 'hall_riverside',
						'congregationId' => 2,
						'secret'         => 'secret-value-for-snapshot',
						'revokedAt'      => null,
					),
				)
			);

			$snap = Hall_Bridge::build_snapshot(
				array(
					'peerId'     => 'lakeside-south',
					'hostPeerId' => 'riverside',
					'hallUid'    => 'hall_riverside',
					'hallName'   => 'Riverside Kingdom Hall',
				)
			);

			$by_key = array();
			foreach ( $snap['hallDuties'] as $row ) {
				$by_key[ $row['weekStart'] . ':' . $row['duty'] ] = $row;
			}

			// #7: Congregation ID 2 ("Lakeside" in Hall_Duties) matches peer "lakeside-south" ("Lakeside South").
			self::assertSame( 'lakeside-south', $by_key['2026-12-28:cleaning']['holderPeerId'] );
			// #6: DB updated_at preserved in UTC ISO-8601.
			self::assertSame( '2026-12-20T09:15:30Z', $by_key['2026-12-28:cleaning']['updatedAt'] );
			// #6: Cleared/unassigned duty emits a tombstone with holderPeerId === null.
			self::assertArrayHasKey( '2026-12-28:gardening', $by_key );
			self::assertNull( $by_key['2026-12-28:gardening']['holderPeerId'] );
			// #7: Unmatched congregation ID 3 ("Pinehurst") emits null instead of a phantom slug.
			self::assertNull( $by_key['2027-01-04:cleaning']['holderPeerId'] );
		}

		/** Problem #7: set_peer_congregation_id updates, unlinks, and validates IDs. */
		public function test_set_peer_congregation_id_updates_and_validates(): void {
			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'         => 'lakeside-south',
						'name'           => 'Lakeside South',
						'role'           => 'partner',
						'platform'       => 'spacefast',
						'hallUid'        => 'hall_riverside',
						'congregationId' => null,
						'secret'         => 'secret-1',
						'revokedAt'      => null,
					),
				)
			);

			self::assertTrue( Hall_Bridge::set_peer_congregation_id( 'lakeside-south', 2 ) );
			self::assertSame( 2, Hall_Bridge::load_peers()['lakeside-south']['congregationId'] );
			self::assertFalse( Hall_Bridge::set_peer_congregation_id( 'lakeside-south', 0 ) );
			self::assertTrue( Hall_Bridge::set_peer_congregation_id( 'lakeside-south', null ) );
			self::assertNull( Hall_Bridge::load_peers()['lakeside-south']['congregationId'] );
			self::assertFalse( Hall_Bridge::set_peer_congregation_id( 'missing-peer', 2 ) );
		}

		/** Problem #11: canonical_route_path handles root and subfolder installs. */
		public function test_canonical_route_path_handles_root_and_subfolder_installs(): void {
			$GLOBALS['clm_test_rest_url'] = 'https://riverside.example.org/wp-json';
			self::assertSame( '/wp-json/clm-hall-bridge/v1/snapshot', Hall_Bridge::canonical_route_path( '/snapshot' ) );
			self::assertSame( '/wp-json/clm-hall-bridge/v1/sync/push', Hall_Bridge::canonical_route_path( 'sync/push' ) );

			$GLOBALS['clm_test_rest_url'] = 'https://riverside.example.org/sub/wp-json';
			self::assertSame( '/sub/wp-json/clm-hall-bridge/v1/snapshot', Hall_Bridge::canonical_route_path( '/snapshot' ) );
			self::assertSame( '/sub/wp-json/clm-hall-bridge/v1/disconnect', Hall_Bridge::canonical_route_path( '/disconnect' ) );
		}

		/** Problem #11: signed route auth works on subfolder install and rejects root path signature. */
		public function test_hmac_auth_succeeds_on_subfolder_install_and_rejects_root_path_signature(): void {
			$GLOBALS['clm_test_rest_url'] = 'https://riverside.example.org/sub/wp-json';
			$secret                       = 'subfolder-secret-value-0001';
			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'    => 'lakeside-south',
						'name'      => 'Lakeside South',
						'role'      => 'partner',
						'platform'  => 'spacefast',
						'hallUid'   => 'hall_riverside',
						'secret'    => $secret,
						'revokedAt' => null,
					),
				)
			);

			$wrong_req = $this->signed_request( 'GET', '/wp-json/clm-hall-bridge/v1/snapshot', 'lakeside-south', $secret );
			self::assertSame( 401, Hall_Bridge_Routes::snapshot( $wrong_req )->get_status() );

			$good_req = $this->signed_request( 'GET', '/sub/wp-json/clm-hall-bridge/v1/snapshot', 'lakeside-south', $secret );
			self::assertSame( 200, Hall_Bridge_Routes::snapshot( $good_req )->get_status() );
		}

		/** Security hardening: outbound partnerBaseUrl validation rejects unsafe URLs. */
		public function test_validates_outbound_https_url(): void {
			self::assertTrue( Hall_Bridge::is_valid_outbound_https_url( 'https://partner.example.org/clm-hall-bridge/v1' ) );
			self::assertTrue( Hall_Bridge::is_valid_outbound_https_url( 'https://partner.example.org:443/api' ) );
			self::assertFalse( Hall_Bridge::is_valid_outbound_https_url( 'http://partner.example.org/api' ) );
			self::assertFalse( Hall_Bridge::is_valid_outbound_https_url( 'https://partner.example.org:8443/api' ) );
			self::assertFalse( Hall_Bridge::is_valid_outbound_https_url( 'https://localhost/api' ) );
			self::assertFalse( Hall_Bridge::is_valid_outbound_https_url( 'https://127.0.0.1/api' ) );
			self::assertFalse( Hall_Bridge::is_valid_outbound_https_url( 'https://10.0.0.5/api' ) );
			self::assertFalse( Hall_Bridge::is_valid_outbound_https_url( 'https://[::1]/api' ) );
			self::assertFalse( Hall_Bridge::is_valid_outbound_https_url( 'https://user:pass@partner.example.org/api' ) );

			$pairing = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
			$resp    = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'          => $pairing['token'],
						'partnerPeerId'  => 'lakeside-south',
						'partnerName'    => 'Lakeside South',
						'partnerBaseUrl' => 'https://127.0.0.1:8443/internal',
					)
				)
			);
			self::assertSame( 400, $resp->get_status() );
		}

		/** Security hardening: atomic nonce replay protection rejects duplicate nonce. */
		public function test_authenticate_request_rejects_replayed_nonce(): void {
			$secret = 'nonce-replay-secret-value-0001';
			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'    => 'lakeside-south',
						'name'      => 'Lakeside South',
						'role'      => 'partner',
						'platform'  => 'spacefast',
						'hallUid'   => 'hall_riverside',
						'secret'    => $secret,
						'revokedAt' => null,
					),
				)
			);

			$path  = Hall_Bridge::canonical_route_path( '/snapshot' );
			$nonce = 'fixed-replay-nonce-123456';

			$first = Hall_Bridge::authenticate_request(
				$this->signed_request( 'GET', $path, 'lakeside-south', $secret, '', $nonce ),
				$path
			);
			self::assertTrue( $first['ok'] );

			$second = Hall_Bridge::authenticate_request(
				$this->signed_request( 'GET', $path, 'lakeside-south', $secret, '', $nonce ),
				$path
			);
			self::assertFalse( $second['ok'] );
			self::assertSame( 401, $second['error']->get_status() );
		}

		/** Regression: blocks IPv4-mapped IPv6, CGNAT, 0.0.0.0/8, numeric/hex/octal/short IPv4, and trailing-dot localhost. */
		public function test_is_valid_outbound_https_url_blocks_ssrf_bypasses(): void {
			$blocked_urls = array(
				'https://[::ffff:127.0.0.1]/',
				'https://[::ffff:169.254.169.254]/',
				'https://[::ffff:10.0.0.1]/',
				'https://[::ffff:192.168.1.1]/',
				'https://[::ffff:7f00:1]/',
				'https://100.64.0.1/',
				'https://2130706433/',
				'https://0x7f000001/',
				'https://0177.0.0.1/',
				'https://127.1/',
				'https://localhost./',
				'https://sub.localhost./',
				'https://[::1]/',
				'https://127.0.0.1/',
				'https://169.254.169.254/',
				'https://10.0.0.1/',
				'https://0.0.0.1/',
			);
			foreach ( $blocked_urls as $url ) {
				self::assertFalse(
					Hall_Bridge::is_valid_outbound_https_url( $url ),
					'Expected SSRF URL to be rejected: ' . $url
				);
			}
		}

		/** Regression: canonical_route_path strips query string and fragment suffixes. */
		public function test_canonical_route_path_strips_query_and_fragment(): void {
			$GLOBALS['clm_test_rest_url'] = 'https://riverside.example.org/sub/wp-json';
			self::assertSame( '/sub/wp-json/clm-hall-bridge/v1/changes', Hall_Bridge::canonical_route_path( '/changes?since=2030-01-01' ) );
			self::assertSame( '/sub/wp-json/clm-hall-bridge/v1/changes', Hall_Bridge::canonical_route_path( '/changes#frag' ) );
			self::assertSame( '/sub/wp-json/clm-hall-bridge/v1/changes', Hall_Bridge::canonical_route_path( '/changes?a=1#frag' ) );
		}

		/** Regression: non-array peer entry fails closed with HTTP 503 instead of being overwritten. */
		public function test_pair_complete_fails_closed_on_non_array_peer_entry(): void {
			$raw = wp_json_encode( array( 'lakeside-south' => 'corrupt-entry' ) );
			self::assertIsString( $raw );
			$GLOBALS['clm_test_options'][ Hall_Bridge::PEERS_SETTING_KEY ] = Crypto::encrypt( $raw, 'setting.private', Hall_Bridge::PEERS_SETTING_KEY, null );

			$pairing = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
			$resp    = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'         => $pairing['token'],
						'partnerPeerId' => 'lakeside-south',
						'partnerName'   => 'Lakeside South',
					)
				)
			);
			self::assertSame( 503, $resp->get_status() );
			self::assertSame( 'clm_bridge_unavailable', $this->response_data( $resp )['error'] ?? null );
		}

		/** Regression: create_pairing_code throws RuntimeException when option persistence fails. */
		public function test_create_pairing_code_throws_on_failed_save(): void {
			$GLOBALS['clm_test_option_write_failure'] = true;

			$this->expectException( \RuntimeException::class );
			Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );
		}

		/** Regression: active lease lock returns 503 on pair_complete and disconnect; expired lock is recovered. */
		public function test_lock_contention_returns_503_and_recovers_expired_lock(): void {
			$secret = 'lock-test-secret-value-0001';
			Hall_Bridge::save_peers(
				array(
					'lakeside-south' => array(
						'peerId'    => 'lakeside-south',
						'name'      => 'Lakeside South',
						'role'      => 'partner',
						'platform'  => 'spacefast',
						'hallUid'   => 'hall_riverside',
						'secret'    => $secret,
						'revokedAt' => null,
					),
				)
			);
			$pairing = Hall_Bridge::create_pairing_code( 'Riverside Kingdom Hall', 'riverside', 'hall_riverside' );

			$GLOBALS['clm_test_options']['clm_hall_bridge_lock'] = (string) wp_json_encode(
				array(
					'token'     => 'other-owner-token',
					'expiresAt' => time() + 60,
				)
			);

			$pair_resp = Hall_Bridge_Routes::pair_complete(
				$this->pair_request(
					array(
						'token'         => $pairing['token'],
						'partnerPeerId' => 'pinehurst',
						'partnerName'   => 'Pinehurst',
					)
				)
			);
			self::assertSame( 503, $pair_resp->get_status() );
			self::assertSame( 'clm_bridge_unavailable', $this->response_data( $pair_resp )['error'] ?? null );

			$disc_path = Hall_Bridge::canonical_route_path( '/disconnect' );
			$disc_resp = Hall_Bridge_Routes::disconnect(
				$this->signed_request( 'POST', $disc_path, 'lakeside-south', $secret )
			);
			self::assertSame( 503, $disc_resp->get_status() );

			// Expired lock is reclaimed automatically and released on exit.
			$GLOBALS['clm_test_options']['clm_hall_bridge_lock'] = (string) wp_json_encode(
				array(
					'token'     => 'stale-owner-token',
					'expiresAt' => time() - 5,
				)
			);
			$value = Hall_Bridge::with_lock( static fn (): string => 'acquired' );
			self::assertSame( 'acquired', $value );
			self::assertArrayNotHasKey( 'clm_hall_bridge_lock', $GLOBALS['clm_test_options'] );
		}
	}
}
