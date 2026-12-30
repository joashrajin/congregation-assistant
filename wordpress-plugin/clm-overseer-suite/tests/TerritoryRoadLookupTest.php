<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Domain\Territory_Road_Lookup;
use PHPUnit\Framework\TestCase;

/** Minimal database double for authoritative territory/group authorization. */
final class TerritoryRoadLookupWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public string $database = 'clm_territory_road_lookup_test';
	public int $territoryGroupId = 7;
	/** @var array<string,string> */
	public array $optionRows = array();
	/** @var list<string> */
	public array $rowQueries = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$token = 'territory_road_lookup_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<int> */
	public function get_col(string $token): array {
		unset($token);
		return array(7);
	}

	public function get_var(string $token): mixed {
		if ('SELECT DATABASE()' === $token) {
			return $this->database;
		}
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		if (str_contains($prepared['query'], 'SELECT GET_LOCK(') || str_contains($prepared['query'], 'SELECT RELEASE_LOCK(')) {
			return '1';
		}
		if (str_contains($prepared['query'], 'SELECT option_value FROM %i WHERE option_name = %s')) {
			return $this->optionRows[(string) ($prepared['args'][1] ?? '')] ?? null;
		}
		return null;
	}

	/** @return list<array<string,string>> */
	public function get_results(string $token, mixed $output = null): array {
		unset($token, $output);
		return array();
	}

	public function query(string $token): int|false {
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		if (str_contains($prepared['query'], 'INSERT INTO %i (option_name, option_value, autoload)')) {
			$name = (string) ($prepared['args'][1] ?? '');
			$this->optionRows[$name] = (string) ($prepared['args'][2] ?? '');
			return 1;
		}
		if (str_contains($prepared['query'], 'DELETE FROM %i WHERE option_name = %s')) {
			$name = (string) ($prepared['args'][1] ?? '');
			$existed = array_key_exists($name, $this->optionRows);
			unset($this->optionRows[$name]);
			return $existed ? 1 : 0;
		}
		return 0;
	}

	public function esc_like(string $value): string {
		return addcslashes($value, '_%\\');
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $token, string $output = ARRAY_A): ?array {
		unset($output);
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		$this->rowQueries[] = $prepared['query'];
		if (! str_contains($prepared['query'], 'SELECT id, group_id FROM %i WHERE id = %s')) {
			return null;
		}
		$id = (string) ($prepared['args'][1] ?? '');
		if ('territory-7' !== $id) {
			return null;
		}
		return array(
			'id' => $id,
			'group_id' => $this->territoryGroupId,
		);
	}
}

final class TerritoryRoadLookupTest extends TestCase {
	private mixed $originalWpdb;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private int $originalUserId;
	private string $originalSessionToken;
	/** @var array<string,mixed> */
	private array $originalHttp;
	private TerritoryRoadLookupWpdb $db;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		$this->originalUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalSessionToken = (string) $GLOBALS['clm_test_session_token'];
		$this->originalHttp = (array) $GLOBALS['clm_test_http'];
		unset($GLOBALS['clm_test_filters']['clm_overseer_territory_overpass_url']);

		$this->db = new TerritoryRoadLookupWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['clm_test_current_user_id'] = 990711;
		$GLOBALS['clm_test_session_token'] = 'territory-road-lookup-browser-session';
		$GLOBALS['clm_test_users'][990711] = new WP_User(
			990711,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		Access::refresh_user_groups(990711);
		$GLOBALS['clm_test_http'] = array(
			'calls' => array(),
			'response' => $this->httpResponse(
				array(
					array(
						'type' => 'way',
						'id' => '9876543210123456789',
						'tags' => array('name' => 'Azalea Road', 'surface' => 'asphalt'),
						'nodes' => array(101, '9876543210123456789'),
						'geometry' => array(
							array('lat' => -29.85, 'lon' => 10.80, 'extra' => 'discarded'),
							array('lat' => -29.84, 'lon' => 10.81),
						),
					)
				)
			),
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = $this->originalUserId;
		$GLOBALS['clm_test_session_token'] = $this->originalSessionToken;
		$GLOBALS['clm_test_http'] = $this->originalHttp;
		unset($GLOBALS['clm_test_filters']['clm_overseer_territory_overpass_url']);
		parent::tearDown();
	}

	public function test_lookup_uses_fixed_bounded_server_request_and_returns_minimized_roads(): void {
		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));

		self::assertSame(
			array(
				'elements' => array(
					array(
						'id' => '9876543210123456789',
						'tags' => array('name' => 'Azalea Road'),
						'geometry' => array(
							array('lat' => -29.85, 'lon' => 10.8),
							array('lat' => -29.84, 'lon' => 10.81),
						),
						'nodeIds' => array('101', '9876543210123456789'),
					),
				),
				'unnamedRoadsIncluded' => true,
				'coverageMode' => 'named_and_unnamed',
			),
			$result
		);
		self::assertCount(1, $GLOBALS['clm_test_http']['calls']);
		$call = $GLOBALS['clm_test_http']['calls'][0];
		self::assertSame('https://overpass-api.de/api/interpreter', $call['url']);
		self::assertSame(12, $call['args']['timeout']);
		self::assertSame(0, $call['args']['redirection']);
		self::assertTrue($call['args']['reject_unsafe_urls']);
		self::assertSame(4_194_305, $call['args']['limit_response_size']);
		self::assertSame(
			$this->expectedRoadQuery(array($this->bounds())),
			$call['args']['body']['data']
		);
		self::assertSame(array('Accept', 'Content-Type'), array_keys($call['args']['headers']));
		self::assertArrayNotHasKey('cookies', $call['args']);
	}

	public function test_lookup_omits_topology_ids_when_provider_does_not_return_nodes(): void {
		$GLOBALS['clm_test_http']['response'] = $this->httpResponse(
			array(
				array(
					'id' => 123,
					'tags' => array('name' => 'Legacy Road'),
					'geometry' => array(
						array('lat' => -29.85, 'lon' => 10.80),
						array('lat' => -29.84, 'lon' => 10.81),
					),
				),
			)
		);

		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));

		self::assertSame(array('id', 'tags', 'geometry'), array_keys($result['elements'][0]));
		self::assertArrayNotHasKey('nodeIds', $result['elements'][0]);
	}

	public function test_lookup_accepts_two_ways_sharing_one_node_at_the_same_coordinate(): void {
		$GLOBALS['clm_test_http']['response'] = $this->httpResponse(
			array(
				array(
					'id' => 123,
					'tags' => array('name' => 'First Road'),
					'nodes' => array(101, 102),
					'geometry' => array(
						array('lat' => -29.85, 'lon' => 10.80),
						array('lat' => -29.84, 'lon' => 10.81),
					),
				),
				array(
					'id' => 124,
					'tags' => array('name' => 'Second Road'),
					'nodes' => array(102, 103),
					'geometry' => array(
						array('lat' => -29.84, 'lon' => 10.81),
						array('lat' => -29.83, 'lon' => 10.82),
					),
				),
			)
		);

		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));

		self::assertCount(2, $result['elements']);
		self::assertSame(array('101', '102'), $result['elements'][0]['nodeIds']);
		self::assertSame(array('102', '103'), $result['elements'][1]['nodeIds']);
	}

	public function test_lookup_rejects_invalid_or_misaligned_topology_ids(): void {
		$invalidNodeLists = array(
			'not a list',
			array(101),
			array(101, 0),
			array(101, '01'),
			array(101, array('unexpected')),
		);
		foreach ($invalidNodeLists as $nodes) {
			$this->db->optionRows = array();
			$GLOBALS['clm_test_http']['calls'] = array();
			$GLOBALS['clm_test_http']['response'] = $this->httpResponse(
				array(
					array(
						'id' => 123,
						'tags' => array('name' => 'Invalid Road'),
						'nodes' => $nodes,
						'geometry' => array(
							array('lat' => -29.85, 'lon' => 10.80),
							array('lat' => -29.84, 'lon' => 10.81),
						),
					),
				)
			);

			try {
				Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
				self::fail('Invalid topology node IDs were accepted.');
			} catch (Domain_Error $error) {
				self::assertSame(503, $error->status());
				self::assertSame('road_lookup_failed', $error->error_code());
			}
			self::assertCount(1, $GLOBALS['clm_test_http']['calls']);
		}
	}

	public function test_lookup_rejects_one_topology_node_at_inconsistent_coordinates(): void {
		$GLOBALS['clm_test_http']['response'] = $this->httpResponse(
			array(
				array(
					'id' => 123,
					'tags' => array('name' => 'First Road'),
					'nodes' => array(101, 102),
					'geometry' => array(
						array('lat' => -29.85, 'lon' => 10.80),
						array('lat' => -29.84, 'lon' => 10.81),
					),
				),
				array(
					'id' => 124,
					'tags' => array('name' => 'Second Road'),
					'nodes' => array(102, 103),
					'geometry' => array(
						array('lat' => -29.83, 'lon' => 10.81),
						array('lat' => -29.82, 'lon' => 10.82),
					),
				),
			)
		);

		try {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
			self::fail('One topology node at two coordinates was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame(503, $error->status());
			self::assertSame('road_lookup_failed', $error->error_code());
		}
	}

	public function test_multipart_lookup_uses_one_fixed_union_query_and_legacy_bounds_remain_supported(): void {
		$second = array('south' => -29.82, 'west' => 10.90, 'north' => -29.80, 'east' => 10.92);
		Territory_Road_Lookup::lookup('territory-7', array('bounds' => array($this->bounds(), $second)));

		self::assertCount(1, $GLOBALS['clm_test_http']['calls']);
		self::assertSame(
			$this->expectedRoadQuery(array($this->bounds(), $second)),
			$GLOBALS['clm_test_http']['calls'][0]['args']['body']['data']
		);
		self::assertStringNotContainsString('poly:', $GLOBALS['clm_test_http']['calls'][0]['args']['body']['data']);
	}

	public function test_expanded_provider_timeout_falls_back_to_one_bounded_named_query(): void {
		$fallback = $this->httpResponse(
			array(
				array(
					'id' => 321,
					'tags' => array('name' => 'Fallback Road'),
					'geometry' => array(
						array('lat' => -29.85, 'lon' => 10.80),
						array('lat' => -29.84, 'lon' => 10.81),
					),
				),
			)
		);
		$GLOBALS['clm_test_http']['response'] = static function () use ($fallback): array {
			if (1 === count($GLOBALS['clm_test_http']['calls'])) {
				return array(
					'response' => array('code' => 504),
					'headers' => array('content-type' => 'application/json'),
					'body' => '{"remark":"secret provider timeout detail"}',
				);
			}
			return $fallback;
		};

		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));

		self::assertFalse($result['unnamedRoadsIncluded']);
		self::assertSame('named_only_provider_fallback', $result['coverageMode']);
		self::assertSame(array('Fallback Road'), array_column(array_column($result['elements'], 'tags'), 'name'));
		self::assertCount(2, $GLOBALS['clm_test_http']['calls']);
		self::assertSame(12, $GLOBALS['clm_test_http']['calls'][0]['args']['timeout']);
		self::assertSame(10, $GLOBALS['clm_test_http']['calls'][1]['args']['timeout']);
		self::assertSame(
			$this->expectedRoadQuery(array($this->bounds()), true, 10),
			$GLOBALS['clm_test_http']['calls'][0]['args']['body']['data']
		);
		self::assertSame(
			$this->expectedRoadQuery(array($this->bounds()), false, 8),
			$GLOBALS['clm_test_http']['calls'][1]['args']['body']['data']
		);
		self::assertStringContainsString('[!"name"]', $GLOBALS['clm_test_http']['calls'][0]['args']['body']['data']);
		self::assertStringNotContainsString('[!"name"]', $GLOBALS['clm_test_http']['calls'][1]['args']['body']['data']);
		$providerState = array_values(array_filter(
			$this->db->optionRows,
			static fn(string $value, string $name): bool => str_contains($name, 'clm_overseer_abuse_state_'),
			ARRAY_FILTER_USE_BOTH
		));
		self::assertCount(1, $providerState);
		$decodedState = json_decode($providerState[0], true, 8, JSON_THROW_ON_ERROR);
		self::assertCount(2, $decodedState['reservations'], 'Each upstream attempt must consume its own provider-budget reservation.');
	}

	public function test_two_retryable_provider_failures_return_one_stable_unavailable_error(): void {
		$GLOBALS['clm_test_http']['response'] = static function (): array|WP_Error {
			if (1 === count($GLOBALS['clm_test_http']['calls'])) {
				return array(
					'response' => array('code' => 504),
					'headers' => array('content-type' => 'text/plain'),
					'body' => 'secret first failure',
				);
			}
			return new WP_Error('http_request_failed', 'secret second failure');
		};

		try {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
			self::fail('Two failed provider attempts were accepted.');
		} catch (Domain_Error $error) {
			self::assertSame(503, $error->status());
			self::assertSame('road_lookup_unavailable', $error->error_code());
			self::assertSame('The road lookup service is temporarily unavailable. Try again shortly.', $error->getMessage());
			self::assertStringNotContainsString('secret', $error->getMessage());
		}
		self::assertCount(2, $GLOBALS['clm_test_http']['calls']);
	}

	public function test_provider_rate_limit_is_not_retried(): void {
		$GLOBALS['clm_test_http']['response'] = array(
			'response' => array('code' => 429),
			'headers' => array('content-type' => 'application/json'),
			'body' => '{"secret":"provider detail"}',
		);

		try {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
			self::fail('A provider rate limit was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame(503, $error->status());
			self::assertSame('road_lookup_unavailable', $error->error_code());
		}
		self::assertCount(1, $GLOBALS['clm_test_http']['calls']);
	}

	public function test_thrown_http_hook_uses_the_named_fallback_without_leaking_details(): void {
		$fallback = $this->httpResponse(
			array(
				array(
					'id' => 654,
					'tags' => array('name' => 'Recovered Road'),
					'geometry' => array(
						array('lat' => -29.85, 'lon' => 10.80),
						array('lat' => -29.84, 'lon' => 10.81),
					),
				),
			)
		);
		$GLOBALS['clm_test_http']['response'] = static function () use ($fallback): array {
			if (1 === count($GLOBALS['clm_test_http']['calls'])) {
				throw new RuntimeException('secret HTTP hook exception');
			}
			return $fallback;
		};

		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));

		self::assertSame('named_only_provider_fallback', $result['coverageMode']);
		self::assertFalse($result['unnamedRoadsIncluded']);
		self::assertSame('Recovered Road', $result['elements'][0]['tags']['name']);
		self::assertCount(2, $GLOBALS['clm_test_http']['calls']);
	}

	public function test_malformed_http_response_is_normalized_to_the_named_fallback(): void {
		$fallback = $this->httpResponse(
			array(
				array(
					'id' => 655,
					'tags' => array('name' => 'Normalized Road'),
					'geometry' => array(
						array('lat' => -29.85, 'lon' => 10.80),
						array('lat' => -29.84, 'lon' => 10.81),
					),
				),
			)
		);
		$GLOBALS['clm_test_http']['response'] = static function () use ($fallback): array {
			if (1 === count($GLOBALS['clm_test_http']['calls'])) {
				return array(
					'response' => array('code' => 200),
					'headers' => array('content-type' => 'application/json'),
					'body' => new stdClass(),
				);
			}
			return $fallback;
		};

		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));

		self::assertSame('named_only_provider_fallback', $result['coverageMode']);
		self::assertSame('Normalized Road', $result['elements'][0]['tags']['name']);
		self::assertCount(2, $GLOBALS['clm_test_http']['calls']);
	}

	public function test_lookup_authorizes_with_only_the_territory_id_and_group(): void {
		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));

		self::assertSame('named_and_unnamed', $result['coverageMode']);
		self::assertSame(array('SELECT id, group_id FROM %i WHERE id = %s'), $this->db->rowQueries);
		self::assertStringNotContainsString('SELECT *', implode("\n", $this->db->rowQueries));
		self::assertStringNotContainsString('geometry_encrypted', implode("\n", $this->db->rowQueries));
		self::assertStringNotContainsString('private_payload_encrypted', implode("\n", $this->db->rowQueries));
	}

	public function test_lookup_assigns_stable_labels_to_unnamed_road_ways(): void {
		$geometry = array(
			array('lat' => -29.85, 'lon' => 10.80),
			array('lat' => -29.84, 'lon' => 10.81),
		);
		$GLOBALS['clm_test_http']['response'] = $this->httpResponse(
			array(
				array(
					'id' => 101,
					'tags' => array('highway' => 'residential', 'name' => 'Azalea Road'),
					'geometry' => $geometry,
				),
				array(
					'id' => 102,
					'tags' => array('highway' => 'motorway', 'ref' => 'N3'),
					'geometry' => $geometry,
				),
				array(
					'id' => 103,
					'tags' => array('highway' => 'service'),
					'geometry' => $geometry,
				),
				array(
					'id' => 104,
					'tags' => array('highway' => 'service', 'service' => 'alley', 'name' => '  '),
					'geometry' => $geometry,
				),
				array(
					'id' => 105,
					'tags' => array('highway' => 'service'),
					'geometry' => $geometry,
				),
			)
		);

		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
		self::assertSame(
			array(
				'Azalea Road',
				'N3',
				'Unnamed service road (OSM way 103)',
				'Unnamed alley (OSM way 104)',
				'Unnamed service road (OSM way 105)',
			),
			array_column(array_column($result['elements'], 'tags'), 'name')
		);
		foreach ($result['elements'] as $element) {
			self::assertSame(array('name'), array_keys($element['tags']));
			self::assertSame($geometry, $element['geometry']);
		}
	}

	public function test_site_provider_budget_blocks_the_seventh_request_before_http(): void {
		for ($request = 1; $request <= 6; ++$request) {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
		}
		self::assertCount(6, $GLOBALS['clm_test_http']['calls']);

		try {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
			self::fail('The seventh road lookup in one minute was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame(429, $error->status());
			self::assertSame('road_lookup_rate_limited', $error->error_code());
		}
		self::assertCount(6, $GLOBALS['clm_test_http']['calls']);
	}

	public function test_multipart_bounds_are_limited_by_section_count_and_summed_area_before_http(): void {
		$twenty = array();
		for ($index = 0; $index < 20; ++$index) {
			$twenty[] = array(
				'south' => -30.0 + ($index * 0.02),
				'west' => 30.0,
				'north' => -29.99 + ($index * 0.02),
				'east' => 30.01,
			);
		}
		Territory_Road_Lookup::lookup('territory-7', array('bounds' => $twenty));
		self::assertCount(1, $GLOBALS['clm_test_http']['calls']);

		$GLOBALS['clm_test_http']['calls'] = array();
		$invalid = array(
			array('bounds' => array()),
			array('bounds' => array_merge($twenty, array($this->bounds()))),
			array('bounds' => array(
				array('south' => -10.0, 'west' => 20.0, 'north' => -8.0, 'east' => 21.1),
				array('south' => 0.0, 'west' => 30.0, 'north' => 2.0, 'east' => 31.1),
			)),
			array('bounds' => array($this->bounds(), $this->bounds() + array('query' => 'node;out;'))),
		);
		foreach ($invalid as $input) {
			try {
				Territory_Road_Lookup::lookup('territory-7', $input);
				self::fail('Invalid multipart road bounds were accepted.');
			} catch (Domain_Error) {
				self::assertSame(array(), $GLOBALS['clm_test_http']['calls']);
			}
		}
	}

	public function test_invalid_or_excessive_bounds_are_rejected_before_http(): void {
		$invalid = array(
			array('bounds' => array('south' => -29.86, 'west' => 10.80, 'north' => -29.84)),
			array('bounds' => array('south' => -29.84, 'west' => 10.80, 'north' => -29.86, 'east' => 10.82)),
			array('bounds' => array('south' => -29.86, 'west' => 10.82, 'north' => -29.84, 'east' => 10.80)),
			array('bounds' => array('south' => -30.0, 'west' => 30.0, 'north' => -24.999999, 'east' => 30.001)),
			array('bounds' => array('south' => -30.0, 'west' => 30.0, 'north' => -29.999, 'east' => 35.000001)),
			array('bounds' => array('south' => -30.0, 'west' => 30.0, 'north' => -28.0, 'east' => 32.000001)),
			array('bounds' => array('south' => -10.0, 'west' => 20.0, 'north' => 0.0, 'east' => 21.0)),
			array('bounds' => $this->bounds() + array('query' => '[out:xml];node;out;')),
			array('bounds' => $this->bounds(), 'url' => 'https://attacker.example'),
		);
		foreach ($invalid as $input) {
			try {
				Territory_Road_Lookup::lookup('territory-7', $input);
				self::fail('Invalid road bounds were accepted.');
			} catch (Domain_Error) {
				self::assertSame(array(), $GLOBALS['clm_test_http']['calls']);
			}
		}
	}

	public function test_exact_span_and_area_limits_are_accepted_without_float_drift(): void {
		$exact = array(
			array('south' => -30.0, 'west' => 30.0, 'north' => -29.9, 'east' => 30.001),
			array('south' => -30.0, 'west' => 30.0, 'north' => -29.999, 'east' => 30.1),
			array('south' => -30.0, 'west' => 30.0, 'north' => -29.95, 'east' => 30.05),
		);
		foreach ($exact as $bounds) {
			$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $bounds));
			self::assertTrue($result['unnamedRoadsIncluded']);
		}
		self::assertCount(3, $GLOBALS['clm_test_http']['calls']);
	}

	public function test_large_legacy_bounds_keep_named_search_without_expanding_the_provider_query(): void {
		$large = array('south' => -30.0, 'west' => 30.0, 'north' => -29.8, 'east' => 30.2);
		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $large));

		self::assertFalse($result['unnamedRoadsIncluded']);
		self::assertSame('named_only_large_boundary', $result['coverageMode']);
		$query = $GLOBALS['clm_test_http']['calls'][0]['args']['body']['data'];
		self::assertSame($this->expectedRoadQuery(array($large), false), $query);
		self::assertStringNotContainsString('[!"name"]', $query);

		$exactLegacyArea = array('south' => -30.0, 'west' => 30.0, 'north' => -28.0, 'east' => 32.0);
		$result = Territory_Road_Lookup::lookup('territory-7', array('bounds' => $exactLegacyArea));
		self::assertFalse($result['unnamedRoadsIncluded']);
		self::assertSame('named_only_large_boundary', $result['coverageMode']);
	}

	public function test_territory_scope_and_browser_session_are_required_before_http(): void {
		$this->db->territoryGroupId = 8;
		try {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
			self::fail('An out-of-scope territory was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
		}
		self::assertSame(array(), $GLOBALS['clm_test_http']['calls']);

		$this->db->territoryGroupId = 7;
		$GLOBALS['clm_test_session_token'] = '';
		$this->expectException(Sensitive_Domain_Error::class);
		Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
	}

	public function test_disabled_provider_and_transport_failures_are_safe_and_do_not_leak_details(): void {
		add_filter('clm_overseer_territory_overpass_url', static fn(): string => 'https://user:secret@attacker.example/private');
		try {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
			self::fail('An unsafe provider URL was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('road_lookup_unavailable', $error->error_code());
		}
		self::assertSame(array(), $GLOBALS['clm_test_http']['calls']);

		unset($GLOBALS['clm_test_filters']['clm_overseer_territory_overpass_url']);
		$GLOBALS['clm_test_http']['response'] = new WP_Error('http_request_failed', 'secret upstream network detail');
		try {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
			self::fail('A transport failure was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame(503, $error->status());
			self::assertSame('road_lookup_unavailable', $error->error_code());
			self::assertStringNotContainsString('secret', $error->getMessage());
			self::assertStringNotContainsString('overpass-api.de', $error->getMessage());
		}
		self::assertCount(2, $GLOBALS['clm_test_http']['calls']);
	}

	public function test_unusable_oversized_and_over_limit_provider_responses_fail_closed(): void {
		$cases = array(
			array('response' => array('code' => 429), 'headers' => array('content-type' => 'application/json'), 'body' => '{"secret":"provider detail"}'),
			array('response' => array('code' => 200), 'headers' => array('content-type' => 'text/html'), 'body' => '<html>secret</html>'),
			array('response' => array('code' => 200), 'headers' => array('content-type' => 'application/json'), 'body' => '{broken'),
			array('response' => array('code' => 200), 'headers' => array('content-type' => 'application/json', 'content-length' => '4194305'), 'body' => '{"elements":[]}'),
		);
		foreach ($cases as $index => $response) {
			$this->db->optionRows = array();
			$GLOBALS['clm_test_http']['calls'] = array();
			$GLOBALS['clm_test_http']['response'] = $response;
			try {
				Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
				self::fail('An unusable provider response was accepted.');
			} catch (Domain_Error $error) {
				self::assertStringNotContainsString('secret', $error->getMessage());
				self::assertSame(3 === $index ? 'too_large' : 'road_lookup_unavailable', $error->error_code());
			}
			self::assertCount(0 === $index ? 1 : 2, $GLOBALS['clm_test_http']['calls']);
		}

		$this->db->optionRows = array();
		$GLOBALS['clm_test_http']['calls'] = array();
		$way = array(
			'id' => 123,
			'tags' => array('name' => 'Road'),
			'geometry' => array(array('lat' => -29.85, 'lon' => 10.80), array('lat' => -29.84, 'lon' => 10.81)),
		);
		$GLOBALS['clm_test_http']['response'] = $this->httpResponse(array_fill(0, 501, $way));
		try {
			Territory_Road_Lookup::lookup('territory-7', array('bounds' => $this->bounds()));
			self::fail('The 501st road sentinel was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('too_large', $error->error_code());
			self::assertStringContainsString('More than 500', $error->getMessage());
		}
	}

	public function test_route_is_object_bound_manager_only_session_checked_and_non_persisting(): void {
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Territory_Road_Lookup.php');

		self::assertStringContainsString("'/territories/(?P<id>[A-Za-z0-9_-]{1,64})/road-lookup'", $routes);
		self::assertStringContainsString("'clm_manage_territories'", $routes);
		self::assertStringContainsString('Territory_Road_Lookup::REST_BODY_MAX_BYTES', $routes);
		self::assertMatchesRegularExpression("#/road-lookup'.*?Territory_Road_Lookup::REST_BODY_MAX_BYTES.*?array\(\),\s*false#s", $routes);
		self::assertStringContainsString("Security::require_cap( 'clm_manage_territories' )", $source);
		self::assertStringContainsString('Security::require_browser_session()', $source);
		self::assertStringContainsString('Territories::require_access(', $source);
		self::assertStringNotContainsString('Territories::get(', $source);
		self::assertStringContainsString('wp_safe_remote_post(', $source);
		self::assertStringNotContainsString('$input[\'query\']', $source);
		self::assertStringNotContainsString('$input[\'url\']', $source);
	}

	/**
	 * @param list<array{south:float,west:float,north:float,east:float}> $boxes
	 */
	private function expectedRoadQuery(array $boxes, bool $includeUnnamed = true, ?int $timeoutSeconds = null): string {
		$timeoutSeconds ??= $includeUnnamed ? 10 : 20;
		$pattern = '^(motorway|motorway_link|trunk|trunk_link|primary|primary_link'
			. '|secondary|secondary_link|tertiary|tertiary_link|unclassified'
			. '|residential|living_street|road)$';
		$statements = '';
		foreach ($boxes as $box) {
			$formatted = implode(
				',',
				array_map(
					static fn(float $coordinate): string => number_format($coordinate, 6, '.', ''),
					array($box['south'], $box['west'], $box['north'], $box['east'])
				)
			);
			$statements .= 'way["highway"]["name"](' . $formatted . ');';
			if ($includeUnnamed) {
				$statements .= 'way["highway"~"' . $pattern . '"][!"name"](' . $formatted . ');'
					. 'way["highway"="service"][!"name"][!"service"](' . $formatted . ');'
					. 'way["highway"="service"]["service"="alley"][!"name"](' . $formatted . ');';
			}
		}
		if (! $includeUnnamed && 1 === count($boxes)) {
			return '[out:json][timeout:' . $timeoutSeconds . '];' . $statements . 'out body geom 501;';
		}
		return '[out:json][timeout:' . $timeoutSeconds . '];(' . $statements . ');out body geom 501;';
	}

	/** @return array{south:float,west:float,north:float,east:float} */
	private function bounds(): array {
		return array('south' => -29.86, 'west' => 10.80, 'north' => -29.84, 'east' => 10.82);
	}

	/** @param list<array<string,mixed>> $elements @return array<string,mixed> */
	private function httpResponse(array $elements): array {
		return array(
			'response' => array('code' => 200),
			'headers' => array('content-type' => 'application/json'),
			'body' => (string) json_encode(array('elements' => $elements), JSON_THROW_ON_ERROR),
		);
	}
}
