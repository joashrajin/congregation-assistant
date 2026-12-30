<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Audit;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\CryptoException;
use CLM\OverseerSuite\Territory_Card_Export;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Sensitive_Domain_Error;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Territory_Map_Cards;
use PHPUnit\Framework\TestCase;

/** Minimal stateful wpdb double for encrypted map-card reads and cascades. */
final class TerritoryMapCardsWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var array<string,mixed> */
	public array $territory = array('id' => 'territory-7', 'group_id' => 7, 'status' => 'active', 'is_exception' => 0);
	/** @var array<string,mixed>|null */
	public ?array $card = null;
	public bool $assigned_row_available = true;
	public string $assigned_assignment_id = 'assignment-7';
	public string $assigned_territory_id = 'territory-7';
	public int $assigned_group_id = 7;
	public string $assigned_assignee_type = 'overseer';
	public ?int $assigned_overseer_user_id = 990701;
	public bool $fail_audit_insert = false;
	/** @var list<int> */
	public array $user_group_ids = array(7);
	/** @var list<int> */
	public array $active_group_ids = array(7);
	/** @var list<array<string,mixed>> */
	public array $export_rows = array();
	/** @var list<array<string,mixed>> */
	public array $mobile_rows = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $mobile_queries = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $export_queries = array();
	/** @var list<array<string,mixed>> */
	public array $boundary_reference_rows = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $boundary_reference_queries = array();
	/** @var list<array<string,mixed>> */
	public array $audit_rows = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $assigned_queries = array();
	/** @var list<string> */
	public array $transaction_queries = array();
	public bool $external_transaction_open = false;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$token = 'territory_map_card_query_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<int> */
	public function get_col(string $token): array {
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		if (str_contains($prepared['query'], 'SELECT id FROM %i WHERE active = 1')) {
			return $this->active_group_ids;
		}
		return $this->user_group_ids;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $token, string $output = ARRAY_A): ?array {
		unset($output);
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		$query = $prepared['query'];
		if (str_contains($query, 'FROM %i a') && str_contains($query, 'LEFT JOIN %i c')) {
			$this->assigned_queries[] = $prepared;
			$current_user_id = (int) ($prepared['args'][7] ?? 0);
			$directly_assigned = 'overseer' === $this->assigned_assignee_type
				&& $this->assigned_overseer_user_id === $current_user_id;
			$group_assigned = 'group' === $this->assigned_assignee_type;
			$assignment_matches = $this->assigned_assignment_id === ($prepared['args'][4] ?? null)
				&& $this->assigned_territory_id === ($prepared['args'][5] ?? null)
				&& $this->assigned_group_id === (int) ($prepared['args'][6] ?? 0)
				&& $this->assigned_territory_id === (string) $this->territory['id'];
			if (! $this->assigned_row_available || ! $assignment_matches || (! $directly_assigned && ! $group_assigned)) {
				return null;
			}
			$row = array_merge(
				array(
					'territory_id' => (string) $this->territory['id'],
					'group_id' => $this->territory['group_id'],
					'rendered_image_encrypted' => null,
					'byte_size' => null,
					'width' => null,
					'height' => null,
					'key_id' => null,
				),
				$this->card ?? array()
			);
			$row['card_captured_at'] = $this->card['updated_at'] ?? null;
			return $row;
		}
		if (str_contains($query, 'FROM %i WHERE id = %s')) {
			return $this->territory;
		}
		if (str_contains($query, 'WHERE territory_id = %s')) {
			return $this->card;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $token, string $output = ARRAY_A): array {
		unset($output);
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		if (str_contains($prepared['query'], 't.group_id static_group_id')) {
			$this->mobile_queries[] = $prepared;
			$rows = array_values(array_filter(
				$this->mobile_rows,
				static fn(array $row): bool => 'active' === ($row['status'] ?? 'active')
					&& 0 === (int) ($row['is_exception'] ?? 0)
			));
			if (str_contains($prepared['query'], "t.allocation_type = 'service_group'")) {
				$groups = array_values(array_filter(
					array_slice($prepared['args'], 3),
					static fn(mixed $value): bool => is_int($value)
				));
				$rows = array_values(array_filter(
					$rows,
					static fn(array $row): bool => 'service_group' === ($row['allocation_type'] ?? null)
						&& in_array((int) ($row['allocation_group_id'] ?? 0), $groups, true)
				));
			}
			if (str_contains($prepared['query'], 't.id = %s')) {
				$id = (string) end($prepared['args']);
				$rows = array_values(array_filter($rows, static fn(array $row): bool => $id === ($row['territory_id'] ?? null)));
			}
			return $rows;
		}
		if (str_contains($prepared['query'], 'card_payload_encrypted') && ! str_contains($prepared['query'], 'rendered_image_encrypted')) {
			$this->boundary_reference_queries[] = $prepared;
			return $this->boundary_reference_rows;
		}
		if (str_contains($prepared['query'], 'rendered_image_encrypted')) {
			$this->export_queries[] = $prepared;
		}
		return $this->export_rows;
	}

	public function query(string $query): int|false {
		$prepared = $this->prepared[$query] ?? null;
		$actual = is_array($prepared)
			? preg_replace('/%i/', (string) ($prepared['args'][0] ?? ''), $prepared['query'], 1)
			: $query;
		$actual = (string) $actual;
		$this->transaction_queries[] = $actual;
		if ((str_starts_with($actual, 'SAVEPOINT clm_external_tx_') || str_starts_with($actual, 'RELEASE SAVEPOINT clm_external_tx_')) && ! $this->external_transaction_open) {
			$this->last_error = 'no external transaction';
			return false;
		}
		$this->last_error = '';
		return 1;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		if (str_contains($table, 'audit_log')) {
			if ($this->fail_audit_insert) {
				$this->last_error = 'forced audit failure';
				return false;
			}
			$this->audit_rows[] = $data;
			++$this->insert_id;
			return 1;
		}
		if (str_contains($table, 'territory_map_cards')) {
			$this->card = $data;
			return 1;
		}
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where): int|false {
		unset($where);
		if (str_contains($table, 'territory_map_cards') && is_array($this->card)) {
			$this->card = array_merge($this->card, $data);
		}
		return 1;
	}

	/** @param array<string,mixed> $where @param list<string> $formats */
	public function delete(string $table, array $where, array $formats = array()): int|false {
		unset($where, $formats);
		if (str_contains($table, 'territory_map_cards')) {
			$this->card = null;
		}
		return 1;
	}
}

final class TerritoryMapCardsTest extends TestCase {
	private mixed $original_wpdb;
	/** @var array<int,WP_User> */
	private array $original_users;
	private int $original_user_id;
	private string $original_session_token;
	private TerritoryMapCardsWpdb $db;

	protected function setUp(): void {
		parent::setUp();
		$this->original_wpdb = $GLOBALS['wpdb'];
		$this->original_users = $GLOBALS['clm_test_users'];
		$this->original_user_id = (int) $GLOBALS['clm_test_current_user_id'];
		$this->original_session_token = (string) $GLOBALS['clm_test_session_token'];
		$this->db = new TerritoryMapCardsWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['clm_test_current_user_id'] = 990701;
		$GLOBALS['clm_test_session_token'] = 'territory-map-card-browser-session';
		$GLOBALS['clm_test_users'][990701] = new WP_User(
			990701,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		Access::refresh_user_groups(990701);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		$GLOBALS['clm_test_users'] = $this->original_users;
		$GLOBALS['clm_test_current_user_id'] = $this->original_user_id;
		$GLOBALS['clm_test_session_token'] = $this->original_session_token;
		parent::tearDown();
	}

	public function test_exact_jpeg_dimensions_and_mime_are_required(): void {
		$valid = $this->jpeg(1600, 800);
		$data_url = 'data:image/jpeg;base64,' . base64_encode($valid);
		self::assertSame($valid, $this->invoke('rendered_image', $data_url));

		try {
			$this->invoke('rendered_image', 'data:image/jpeg;base64,' . base64_encode($this->jpeg(800, 800)));
			self::fail('A wrong-size JPEG was accepted.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('1600 by 800', $error->getMessage());
		}

		try {
			$this->invoke('rendered_image', 'data:image/jpeg;base64,' . base64_encode("\x89PNG\r\n\x1a\nnot-a-jpeg"));
			self::fail('A non-JPEG payload was accepted.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('JPEG', $error->getMessage());
		}
	}

	public function test_editor_metadata_contract_is_exact_and_bounded(): void {
		$metadata = $this->metadata();
		self::assertSame($metadata, $this->invoke('editor_metadata', $metadata));
		self::assertGreaterThan(4 * (int) ceil(2_000_000 / 3) + 512_000, Territory_Map_Cards::REST_BODY_MAX_BYTES);

		$invalid = $metadata;
		$invalid['view']['center']['lat'] = INF;
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['view']['zoom'] = 20;
		$this->assertMetadataRejected($invalid);

		foreach (array(0, 2, 16, 19) as $zoom) {
			$valid_zoom = $metadata;
			$valid_zoom['view']['zoom'] = $zoom;
			$normalized_zoom = $this->invoke('editor_metadata', $valid_zoom);
			self::assertSame($zoom, $normalized_zoom['view']['zoom']);
			self::assertSame(4, $normalized_zoom['version'], 'A whole-level zoom keeps the version 4 shape.');
		}

		foreach (array(1.75, 16.25, 16.5, 17.75, 18.75) as $zoom) {
			$quarter_zoom = $metadata;
			$quarter_zoom['view']['zoom'] = $zoom;
			$this->assertMetadataRejected($quarter_zoom);

			$quarter_zoom['version'] = 5;
			$normalized_quarter = $this->invoke('editor_metadata', $quarter_zoom);
			self::assertSame($zoom, $normalized_quarter['view']['zoom']);
			self::assertSame(5, $normalized_quarter['version'], 'Quarter-level zoom requires the version 5 shape.');
			self::assertSame($normalized_quarter, $this->decryptMetadata($normalized_quarter));
		}

		$whole_v5 = $metadata;
		$whole_v5['version'] = 5;
		$whole_v5['view']['zoom'] = 17;
		$normalized_whole_v5 = $this->invoke('editor_metadata', $whole_v5);
		self::assertSame(4, $normalized_whole_v5['version'], 'A whole-level version 5 write is stored in the readable version 4 shape.');
		self::assertSame(17, $normalized_whole_v5['view']['zoom']);

		foreach (array(-0.25, 16.1, 16.125, 19.25, 20) as $zoom) {
			$invalid_zoom = $metadata;
			$invalid_zoom['version'] = 5;
			$invalid_zoom['view']['zoom'] = $zoom;
			$this->assertMetadataRejected($invalid_zoom);
		}

		foreach (array(-180, 0, 180) as $rotation) {
			$valid_rotation = $metadata;
			$valid_rotation['view']['rotation'] = $rotation;
			self::assertSame($rotation, $this->invoke('editor_metadata', $valid_rotation)['view']['rotation']);
		}

		foreach (array(-181, 181, 22.5, '15') as $rotation) {
			$invalid = $metadata;
			$invalid['view']['rotation'] = $rotation;
			$this->assertMetadataRejected($invalid);
		}

		$invalid = $metadata;
		unset($invalid['view']['rotation']);
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['view']['unexpected'] = true;
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['boundarySections'][0] = array_slice($invalid['boundarySections'][0], 0, 2);
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['boundary'] = $invalid['boundarySections'][0];
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		unset($invalid['boundarySections']);
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['highlights'][0]['osmWayId'] = 123;
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['attribution'] = 'Map data';
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['roadStyle']['color'] = '#123';
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['roadStyle']['color'] = 'url(#green)';
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['roadStyle']['opacity'] = 0.14;
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['roadStyle']['opacity'] = 0.71;
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['roadStyle']['opacity'] = 0.351;
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['roadStyle']['unexpected'] = true;
		$this->assertMetadataRejected($invalid);

		$invalid = $metadata;
		$invalid['version'] = 6;
		$this->assertMetadataRejected($invalid);
		$this->assertStoredMetadataRejected($invalid);
	}

	public function test_put_rejects_missing_or_mismatched_renderer_revision_before_image_validation_or_writes(): void {
		$base = array(
			'renderedImageDataUrl' => 'not-a-jpeg-data-url',
			'editorMetadata' => array('not' => 'valid metadata'),
		);
		$cases = array(
			'missing' => $base,
			'older' => array_merge($base, array('rendererRevision' => Territory_Map_Cards::RENDERER_REVISION - 1)),
			'newer' => array_merge($base, array('rendererRevision' => Territory_Map_Cards::RENDERER_REVISION + 1)),
			'string' => array_merge($base, array('rendererRevision' => (string) Territory_Map_Cards::RENDERER_REVISION)),
		);

		foreach ($cases as $label => $input) {
			try {
				Territory_Map_Cards::put('territory-7', $input);
				self::fail("The {$label} renderer revision was accepted.");
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status(), $label);
				self::assertSame('stale_map_card_renderer', $error->error_code(), $label);
				self::assertStringContainsString('Keep this tab open as a reference', $error->getMessage(), $label);
				self::assertStringContainsString('Open Territory Admin in a new tab', $error->getMessage(), $label);
			}

			self::assertNull($this->db->card, $label);
			self::assertSame(array(), $this->db->transaction_queries, $label);
			self::assertSame(array(), $this->db->audit_rows, $label);
		}
	}

	public function test_map_card_put_route_accepts_only_the_current_renderer_contract_fields(): void {
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');

		self::assertStringContainsString(
			"Controller::body( \$r, array( 'renderedImageDataUrl', 'editorMetadata', 'rendererRevision' ), Territory_Map_Cards::REST_BODY_MAX_BYTES )",
			$routes,
		);
	}

	public function test_v2_v3_put_and_stored_v1_v2_v3_metadata_upgrade_to_one_boundary_section(): void {
		$v2 = $this->legacyMetadata(2);
		$normalized_v2_put = $this->invoke('editor_metadata', $v2);
		self::assertSame(4, $normalized_v2_put['version']);
		self::assertSame(array($v2['boundary']), $normalized_v2_put['boundarySections']);
		self::assertArrayNotHasKey('boundary', $normalized_v2_put);
		self::assertSame(0, $normalized_v2_put['view']['rotation']);

		$v3 = $this->legacyMetadata(3);
		$normalized_v3_put = $this->invoke('editor_metadata', $v3);
		self::assertSame(4, $normalized_v3_put['version']);
		self::assertSame($v3['boundarySections'], $normalized_v3_put['boundarySections']);
		self::assertSame(0, $normalized_v3_put['view']['rotation']);
		self::assertSame($normalized_v3_put, $this->decryptMetadata($v3));

		$invalid_v3 = $v3;
		$invalid_v3['view']['rotation'] = 15;
		$this->assertMetadataRejected($invalid_v3);
		$this->assertStoredMetadataRejected($invalid_v3);

		$legacy = $this->legacyMetadata(1);

		$this->assertMetadataRejected($legacy);
		$normalized = $this->decryptMetadata($legacy);

		self::assertSame(4, $normalized['version']);
		self::assertSame(array($legacy['boundary']), $normalized['boundarySections']);
		self::assertArrayNotHasKey('boundary', $normalized);
		self::assertSame(array('color' => '#15803d', 'opacity' => 0.35), $normalized['roadStyle']);
		self::assertSame(0, $normalized['view']['rotation']);
		self::assertSame($normalized, $this->invoke('editor_metadata', $normalized));
		self::assertSame($normalized, $this->decryptMetadata($normalized));

		$normalized_stored_v2 = $this->decryptMetadata($v2);
		self::assertSame($normalized_v2_put, $normalized_stored_v2);

		$invalid = $legacy;
		$invalid['roadStyle'] = array('color' => '#15803d', 'opacity' => 0.35);
		$this->assertStoredMetadataRejected($invalid);

		$invalid = $v2;
		unset($invalid['roadStyle']);
		$this->assertMetadataRejected($invalid);
		$this->assertStoredMetadataRejected($invalid);
	}

	public function test_stored_empty_v1_v2_v3_boundaries_upgrade_without_weakening_v4_writes(): void {
		foreach (array(1, 2) as $version) {
			$legacy = $this->legacyMetadata($version);
			$legacy['boundary'] = array();
			$legacy['highlights'] = array();

			$normalized = $this->decryptMetadata($legacy);
			self::assertSame(4, $normalized['version']);
			self::assertSame(array(), $normalized['boundarySections']);
			self::assertArrayNotHasKey('boundary', $normalized);

			$row = array(
				'territory_id' => 'territory-7',
				'card_payload_encrypted' => Security::encrypt_json($legacy, 'territory.map_card.payload', 'territory-7', 7),
			);
			self::assertSame($legacy, $this->invoke('decrypt_metadata_for_rewrap', $row, 7));
		}

		$legacy_v2_write = $this->legacyMetadata(2);
		$legacy_v2_write['boundary'] = array();
		$legacy_v2_write['highlights'] = array();
		$this->assertMetadataRejected($legacy_v2_write);

		$v4_write = $this->metadata();
		$v4_write['boundarySections'] = array();
		$v4_write['highlights'] = array();
		$this->assertMetadataRejected($v4_write);
		$this->assertStoredMetadataRejected($v4_write);
	}

	public function test_exact_cap_v2_v3_put_and_canonical_response_round_trip(): void {
		foreach (array(2, 3) as $version) {
			$legacy = $this->largeLegacyMetadataAtSizeCap($version);
			$legacy_json = wp_json_encode($legacy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			self::assertIsString($legacy_json);
			self::assertSame(512_000, strlen($legacy_json));

			$canonical = $this->invoke('editor_metadata', $legacy);
			$canonical_json = wp_json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			self::assertIsString($canonical_json);
			self::assertGreaterThan(512_000, strlen($canonical_json));
			self::assertSame($canonical, $this->invoke('editor_metadata', $canonical));

			$rotated_oversized = $canonical;
			$rotated_oversized['view']['rotation'] = 15;
			$this->assertMetadataTooLarge($rotated_oversized);

			$oversized = $legacy;
			foreach ($oversized['highlights'] as &$highlight) {
				if (strlen($highlight['name']) <= 200) {
					// Exceed both this version's cap and the smaller equivalent
					// legacy shape used only for canonical round-trip compatibility.
					$highlight['name'] .= str_repeat('x', 100);
					break;
				}
			}
			unset($highlight);
			$this->assertMetadataTooLarge($oversized);
		}
	}

	public function test_stored_v1_v2_v3_size_caps_are_checked_before_v4_upgrade(): void {
		foreach (array(1, 2, 3) as $version) {
			$legacy = $this->largeLegacyMetadataAtSizeCap($version);
			$legacy_json = wp_json_encode($legacy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			self::assertIsString($legacy_json);
			self::assertSame(512_000, strlen($legacy_json));

			$normalized = $this->decryptMetadata($legacy);
			$normalized_json = wp_json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			self::assertIsString($normalized_json);
			self::assertGreaterThan(512_000, strlen($normalized_json));
			self::assertSame(4, $normalized['version']);
			self::assertSame(3 === $version ? $legacy['boundarySections'] : array($legacy['boundary']), $normalized['boundarySections']);
			self::assertSame(array('color' => '#15803d', 'opacity' => 0.35), $normalized['roadStyle']);
			self::assertSame(0, $normalized['view']['rotation']);
		}
	}

	public function test_editor_metadata_rejects_undrawable_boundaries_and_zero_length_paths(): void {
		$invalid = $this->metadata();
		$invalid['boundarySections'][0] = array(
			array('lat' => 0, 'lng' => 0),
			array('lat' => 1, 'lng' => 1),
			array('lat' => 2, 'lng' => 2),
		);
		$this->assertMetadataRejected($invalid);

		$invalid = $this->metadata();
		$invalid['boundarySections'][0] = array(
			array('lat' => 0, 'lng' => 0),
			array('lat' => 1, 'lng' => 1),
			array('lat' => 0, 'lng' => 1),
			array('lat' => 1, 'lng' => 0),
		);
		$this->assertMetadataRejected($invalid);

		$invalid = $this->metadata();
		$invalid['boundarySections'][0] = array(
			array('lat' => 0, 'lng' => 0),
			array('lat' => 0, 'lng' => 1),
			array('lat' => 1, 'lng' => 1),
			array('lat' => 0, 'lng' => 1),
		);
		$this->assertMetadataRejected($invalid);

		$invalid = $this->metadata();
		$invalid['highlights'][0]['points'] = array(
			array('lat' => -29.85, 'lng' => 10.87),
			array('lat' => -29.85, 'lng' => 10.87),
			array('lat' => -29.85, 'lng' => 10.87),
		);
		$this->assertMetadataRejected($invalid);

		$closed = $this->metadata();
		$closed['boundarySections'][0][] = $closed['boundarySections'][0][0];
		self::assertSame($closed, $this->invoke('editor_metadata', $closed));
	}

	public function test_boundary_sections_are_bounded_by_part_count_and_aggregate_points(): void {
		$exact_sections = $this->metadata();
		$exact_sections['boundarySections'] = $this->boundarySections(20, 60);
		self::assertSame($exact_sections, $this->invoke('editor_metadata', $exact_sections));

		$too_many_sections = $exact_sections;
		$too_many_sections['boundarySections'] = $this->boundarySections(21, 63);
		$this->assertMetadataTooLarge($too_many_sections);

		$exact_points = $this->metadata();
		$exact_points['boundarySections'] = $this->boundarySections(20, 1000);
		$exact_points['highlights'] = array();
		self::assertSame($exact_points, $this->invoke('editor_metadata', $exact_points));

		$too_many_points = $exact_points;
		$too_many_points['boundarySections'] = $this->boundarySections(20, 1001);
		$this->assertMetadataTooLarge($too_many_points);

		$empty_section = $this->metadata();
		$empty_section['boundarySections'][] = array();
		$this->assertMetadataRejected($empty_section);

		$malformed_depth = $this->metadata();
		$malformed_depth['boundarySections'][0] = array($malformed_depth['boundarySections'][0]);
		$this->assertMetadataRejected($malformed_depth);
	}

	public function test_storage_encrypts_image_and_editor_payload_without_plaintext(): void {
		$image = $this->jpeg(1600, 800);
		$metadata = $this->metadata();
		$values = $this->invoke('storage_values', 'territory-7', 7, $image, $metadata, '2030-01-02 03:04:05', 990701);

		self::assertStringNotContainsString('Manual trace 1', $values['card_payload_encrypted']);
		self::assertStringNotContainsString(base64_encode($image), $values['rendered_image_encrypted']);
		self::assertSame($image, Crypto::decrypt($values['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', 7));
		self::assertSame($metadata, Security::decrypt_json($values['card_payload_encrypted'], 'territory.map_card.payload', 'territory-7', 7));
		self::assertSame(
			$this->invoke('renderer_provenance', 'territory-7', $image, Territory_Map_Cards::RENDERER_REVISION),
			$values['renderer_provenance']
		);
		$unkeyedCandidate = Territory_Map_Cards::RENDERER_REVISION . ':' . hash(
			'sha256',
			"territory-map-card-renderer\0territory-7\0" . Territory_Map_Cards::RENDERER_REVISION . "\0" . $image
		);
		self::assertNotSame($unkeyedCandidate, $values['renderer_provenance']);
		self::assertSame('2030-01-02T03:04:05Z', $this->invoke('captured_at', '2030-01-02 03:04:05'));
	}

	public function test_unassigned_storage_uses_null_encryption_context_without_collapsing_to_group_zero(): void {
		$image = $this->jpeg(1600, 800);
		$metadata = $this->metadata();
		$values = $this->invoke('storage_values', 'territory-unassigned', null, $image, $metadata, '2030-01-02 03:04:05', 990701);

		self::assertNull($values['group_id']);
		self::assertSame($image, Crypto::decrypt($values['rendered_image_encrypted'], 'territory.map_card.image', 'territory-unassigned', null));
		self::assertSame($metadata, Security::decrypt_json($values['card_payload_encrypted'], 'territory.map_card.payload', 'territory-unassigned', null));
		try {
			Crypto::decrypt($values['rendered_image_encrypted'], 'territory.map_card.image', 'territory-unassigned', 7);
			self::fail('An unassigned image was decryptable under a numbered group context.');
		} catch (CryptoException) {
			self::assertTrue(true);
		}
	}

	public function test_group_move_rewraps_and_territory_delete_removes_card_atomically(): void {
		$image = $this->jpeg(1600, 800);
		$metadata = $this->metadata();
		$this->db->card = array_merge(
			array(
				'territory_id' => 'territory-7',
				'created_by' => 990701,
				'created_at' => '2030-01-01 00:00:00',
			),
			$this->invoke('storage_values', 'territory-7', 7, $image, $metadata, '2030-01-01 00:00:00', 990701)
		);

		Db::transaction(static fn (): mixed => Territory_Map_Cards::rewrap_for_group_move('territory-7', 7, 8));
		self::assertSame(8, $this->db->card['group_id']);
		self::assertSame(
			Territory_Map_Cards::RENDERER_REVISION,
			$this->invoke('stored_renderer_revision', $this->db->card['renderer_provenance'], 'territory-7', $image),
			'Rewrapping must preserve the image-bound renderer provenance.'
		);
		self::assertSame($image, Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', 8));
		self::assertSame($metadata, Security::decrypt_json($this->db->card['card_payload_encrypted'], 'territory.map_card.payload', 'territory-7', 8));
		try {
			Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', 7);
			self::fail('The moved image remained decryptable under its old group context.');
		} catch (CryptoException) {
			self::assertTrue(true);
		}
		try {
			Security::decrypt_json($this->db->card['card_payload_encrypted'], 'territory.map_card.payload', 'territory-7', 7);
			self::fail('The moved metadata remained decryptable under its old group context.');
		} catch (CryptoException) {
			self::assertTrue(true);
		}

		self::assertSame('2030-01-01 00:00:00', $this->db->card['updated_at'], 'Rewrapping must not change the capture time.');
		self::assertTrue(Db::transaction(static fn (): bool => Territory_Map_Cards::delete_for_territory('territory-7', 8, 'territory.map_card.delete_cascade')));
		self::assertNull($this->db->card);
		self::assertSame(array('START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'COMMIT'), $this->db->transaction_queries);
		self::assertSame('territory.map_card.rewrap', $this->db->audit_rows[0]['action_name']);
		self::assertSame('territory.map_card.delete_cascade', $this->db->audit_rows[1]['action_name']);
	}

	public function test_group_move_rewraps_through_unassigned_scope_in_both_directions(): void {
		$image = $this->jpeg(1600, 800);
		$metadata = $this->metadata();
		$this->db->card = array_merge(
			array(
				'territory_id' => 'territory-7',
				'created_by' => 990701,
				'created_at' => '2030-01-01 00:00:00',
			),
			$this->invoke('storage_values', 'territory-7', 7, $image, $metadata, '2030-01-01 00:00:00', 990701)
		);

		Db::transaction(static fn (): mixed => Territory_Map_Cards::rewrap_for_group_move('territory-7', 7, null));
		self::assertNull($this->db->card['group_id']);
		self::assertSame($image, Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', null));
		self::assertSame($metadata, Security::decrypt_json($this->db->card['card_payload_encrypted'], 'territory.map_card.payload', 'territory-7', null));
		try {
			Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', 7);
			self::fail('The unassigned image remained decryptable under its old group context.');
		} catch (CryptoException) {
			self::assertTrue(true);
		}

		Db::transaction(static fn (): mixed => Territory_Map_Cards::rewrap_for_group_move('territory-7', null, 8));
		self::assertSame(8, $this->db->card['group_id']);
		self::assertSame($image, Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', 8));
		self::assertSame($metadata, Security::decrypt_json($this->db->card['card_payload_encrypted'], 'territory.map_card.payload', 'territory-7', 8));
		try {
			Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', null);
			self::fail('The reassigned image remained decryptable under its unassigned context.');
		} catch (CryptoException) {
			self::assertTrue(true);
		}
	}

	public function test_group_move_preserves_exact_cap_v1_v2_v3_storage_while_reads_upgrade_it(): void {
		$image = $this->jpeg(1600, 800);
		foreach (array(1, 2, 3) as $version) {
			$legacy = $this->largeLegacyMetadataAtSizeCap($version);
			$this->db->card = array_merge(
				array(
					'territory_id' => 'territory-7',
					'created_by' => 990701,
					'created_at' => '2030-01-01 00:00:00',
				),
				$this->invoke('storage_values', 'territory-7', 7, $image, $legacy, '2030-01-01 00:00:00', 990701)
			);

			Db::transaction(static fn (): mixed => Territory_Map_Cards::rewrap_for_group_move('territory-7', 7, 8));

			$stored_metadata = Security::decrypt_json($this->db->card['card_payload_encrypted'], 'territory.map_card.payload', 'territory-7', 8);
			$stored_json = wp_json_encode($stored_metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			self::assertIsString($stored_json);
			self::assertSame(512_000, strlen($stored_json));
			$legacy_json = wp_json_encode($legacy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			self::assertIsString($legacy_json);
			self::assertSame(
				hash('sha256', $legacy_json),
				hash('sha256', $stored_json),
				'The validated legacy JSON representation must survive rewrap byte-for-byte.'
			);

			$metadata = $this->invoke('decrypt_metadata', $this->db->card, 8);
			self::assertSame(4, $metadata['version']);
			self::assertSame(3 === $version ? $legacy['boundarySections'] : array($legacy['boundary']), $metadata['boundarySections']);
			self::assertSame(array('color' => '#15803d', 'opacity' => 0.35), $metadata['roadStyle']);
			self::assertSame(0, $metadata['view']['rotation']);
			$upgraded_json = wp_json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
			self::assertIsString($upgraded_json);
			self::assertGreaterThan(512_000, strlen($upgraded_json));
			self::assertSame($image, Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', 8));

			try {
				Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-7', 7);
				self::fail('The upgraded image remained decryptable under its old group context.');
			} catch (CryptoException) {
				self::assertTrue(true);
			}
			try {
				$this->invoke('decrypt_metadata', $this->db->card, 7);
				self::fail('The preserved legacy metadata remained decryptable under its old group context.');
			} catch (CryptoException) {
				self::assertTrue(true);
			}
		}
	}

	public function test_get_returns_stable_empty_projection_and_audits_reveal(): void {
		$result = Territory_Map_Cards::get('territory-7');

		self::assertSame('territory-7', $result['territoryId']);
		self::assertSame(7, $result['groupId']);
		self::assertNull($result['renderedImageDataUrl']);
		self::assertNull($result['editorMetadata']);
		self::assertNull($result['rendererRevision']);
		self::assertNull($result['capturedAt']);
		self::assertCount(1, $this->db->audit_rows);
		self::assertSame('territory.map_card.reveal', $this->db->audit_rows[0]['action_name']);
	}

	public function test_mobile_all_portfolio_includes_every_active_non_exception_static_card_without_exposing_geometry(): void {
		$this->db->mobile_rows = array(
			$this->mobileRow(
				array(
					'territory_id' => 'territory-unassigned',
					'number' => 1,
					'locality' => str_repeat('L', 190),
				)
			),
			$this->mobileRow(
				array(
					'territory_id' => 'territory-group',
					'number' => 2,
					'locality' => 'Allocated locality',
					'allocation_type' => 'service_group',
					'allocation_group_id' => 12,
					'allocation_group_label' => null,
					'allocation_purpose' => 'convention_campaign',
					'allocation_assigned_date' => '2030-08-05',
					'allocation_estimated_completion_date' => '2030-08-19',
					'card_present' => 1,
				)
			),
			$this->mobileRow(array('territory_id' => 'territory-retired', 'status' => 'retired')),
			$this->mobileRow(array('territory_id' => 'territory-exception', 'is_exception' => 1)),
		);

		$cards = Territory_Map_Cards::mobile_cards('all', array(7));

		self::assertSame(array('territory-unassigned', 'territory-group'), array_column($cards, 'territoryId'));
		self::assertSame('Unassigned', $cards[0]['responsibleLabel']);
		self::assertFalse($cards[0]['hasPreview']);
		self::assertNull($cards[0]['assignedDate']);
		self::assertSame('Group 12', $cards[1]['responsibleLabel']);
		self::assertTrue($cards[1]['hasPreview']);
		self::assertSame('convention_campaign', $cards[1]['allocationPurpose']);
		self::assertSame('2030-08-05', $cards[1]['assignedDate']);
		self::assertSame('2030-08-19', $cards[1]['estimatedCompletionDate']);
		foreach ($cards as $card) {
			self::assertSame(
				array(
					'territoryId',
					'number',
					'locality',
					'territoryType',
					'allocationType',
					'allocationPurpose',
					'responsibleLabel',
					'assignedDate',
					'estimatedCompletionDate',
					'hasPreview',
				),
				array_keys($card)
			);
		}
		self::assertCount(1, $this->db->mobile_queries);
		$query = $this->db->mobile_queries[0]['query'];
		self::assertStringContainsString("t.status = 'active'", $query);
		self::assertStringContainsString('t.is_exception = 0', $query);
		self::assertStringContainsString('c.territory_id IS NULL', $query);
		self::assertStringContainsString('c.group_id card_group_id', $query);
		self::assertStringNotContainsString('rendered_image_encrypted', $query);
		self::assertStringNotContainsString('card_payload_encrypted', $query);
		self::assertStringNotContainsString('territory_assignments', $query);
		self::assertStringNotContainsString("t.allocation_type = 'service_group'", $query);
	}

	public function test_mobile_portfolio_fails_closed_for_a_cross_scope_saved_card(): void {
		$this->db->mobile_rows = array(
			$this->mobileRow(
				array(
					'territory_id' => 'territory-corrupt-card',
					'static_group_id' => 7,
					'card_group_id' => 8,
					'card_present' => 1,
				)
			),
		);

		try {
			Territory_Map_Cards::mobile_cards('all', array(7));
			self::fail('A cross-scope saved card was advertised in the mobile portfolio.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('invalid ownership', $error->getMessage());
		}
	}

	public function test_audit_persists_minimized_mobile_territory_card_context(): void {
		$result = Audit::log(
			'mobile.territory_card.preview',
			'territory_map_card',
			'territory-7',
			7,
			'success',
			array(
				'access_mode'      => 'allocated',
				'card_count'       => 3,
				'byte_size'        => 12345,
				'revision'         => str_repeat('a', 64),
				'geometry_synced'  => true,
				'renderer_revision' => Territory_Map_Cards::RENDERER_REVISION,
				'private_value'    => 'must-not-persist',
			),
			990701
		);

		self::assertNotFalse($result);
		self::assertCount(1, $this->db->audit_rows);
		self::assertSame(
			array(
				'access_mode'       => 'allocated',
				'card_count'        => 3,
				'byte_size'         => 12345,
				'revision'          => str_repeat('a', 64),
				'geometry_synced'   => true,
				'renderer_revision' => Territory_Map_Cards::RENDERER_REVISION,
			),
			json_decode((string) $this->db->audit_rows[0]['metadata'], true, 8, JSON_THROW_ON_ERROR)
		);
	}

	public function test_mobile_allocated_portfolio_uses_only_durable_active_service_group_allocation(): void {
		$this->db->mobile_rows = array(
			$this->mobileRow(
				array(
					'territory_id' => 'territory-group-7',
					'allocation_type' => 'service_group',
					'allocation_group_id' => 7,
					'allocation_group_label' => 'Group 7',
				)
			),
			$this->mobileRow(
				array(
					'territory_id' => 'territory-group-8',
					'allocation_type' => 'service_group',
					'allocation_group_id' => 8,
					'allocation_group_label' => 'Group 8',
				)
			),
			$this->mobileRow(array('territory_id' => 'territory-unassigned')),
			$this->mobileRow(
				array(
					'territory_id' => 'territory-midweek',
					'allocation_type' => 'midweek_group',
				)
			),
		);

		$cards = Territory_Map_Cards::mobile_cards('allocated', array(7));

		self::assertSame(array('territory-group-7'), array_column($cards, 'territoryId'));
		$query = $this->db->mobile_queries[0];
		self::assertStringContainsString("t.allocation_type = 'service_group'", $query['query']);
		self::assertStringContainsString('t.allocation_group_id IN (%d)', $query['query']);
		self::assertStringContainsString('allocation_group.id IS NOT NULL', $query['query']);
		self::assertStringNotContainsString('territory_assignments', $query['query']);
		self::assertSame(array('wp_clm_territories', 'wp_clm_groups', 'wp_clm_territory_map_cards', 7), $query['args']);
	}

	public function test_mobile_portfolio_uses_the_canonical_list_limit_error(): void {
		for ($number = 1; $number <= 501; ++$number) {
			$this->db->mobile_rows[] = $this->mobileRow(
				array(
					'territory_id' => 'territory-' . $number,
					'number' => $number,
				)
			);
		}

		try {
			Territory_Map_Cards::mobile_cards('all', array(7));
			self::fail('An oversized mobile territory portfolio was returned.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('list_limit_exceeded', $error->error_code());
		}
	}

	public function test_mobile_detail_and_preview_expose_only_names_and_exact_saved_jpeg_reference(): void {
		$image = $this->jpeg(1600, 800);
		$metadata = $this->metadata();
		$metadata['highlights'][] = $metadata['highlights'][0];
		$metadata['highlights'][] = array(
			'osmWayId' => '123',
			'name' => 'Second Road',
			'points' => array(
				array('lat' => -29.85, 'lng' => 10.87),
				array('lat' => -29.84, 'lng' => 10.88),
			),
		);
		$metadata['highlights'][] = array(
			'osmWayId' => '42',
			'name' => '42',
			'points' => array(
				array('lat' => -29.83, 'lng' => 10.89),
				array('lat' => -29.82, 'lng' => 10.90),
			),
		);
		$this->db->mobile_rows = array(
			$this->mobileStoredRow('territory-preview', 7, $image, $metadata),
		);

		$detail = Territory_Map_Cards::mobile_card('territory-preview', 'all', array(7));
		$preview = Territory_Map_Cards::mobile_card_preview('territory-preview', 'all', array(7));

		self::assertSame(array('Manual trace 1', 'Second Road', '42'), $detail['highlightedRoads']);
		self::assertSame(array('Manual trace 1', 'Second Road', '42'), json_decode(wp_json_encode($detail['highlightedRoads']), true, 512, JSON_THROW_ON_ERROR));
		self::assertSame(hash('sha256', $image), $detail['mapCard']['revision']);
		self::assertSame(strlen($image), $detail['mapCard']['byteSize']);
		self::assertSame(1600, $detail['mapCard']['width']);
		self::assertSame(800, $detail['mapCard']['height']);
		self::assertSame('2030-01-02 03:04:05', $detail['mapCard']['capturedAt']);
		self::assertArrayNotHasKey('boundary', $detail);
		self::assertArrayNotHasKey('boundarySections', $detail);
		self::assertArrayNotHasKey('coordinates', $detail);
		self::assertArrayNotHasKey('points', $detail);
		self::assertArrayNotHasKey('editorMetadata', $detail);
		self::assertArrayNotHasKey('privateNotes', $detail);
		self::assertArrayNotHasKey('doNotCalls', $detail);
		self::assertSame($image, $preview['bytes']);
		self::assertSame($detail['mapCard'], array_diff_key($preview, array('bytes' => true)));
		self::assertStringContainsString('rendered_image_encrypted', $this->db->mobile_queries[0]['query']);
		self::assertStringContainsString('card_payload_encrypted', $this->db->mobile_queries[0]['query']);
		self::assertStringContainsString('rendered_image_encrypted', $this->db->mobile_queries[1]['query']);
		self::assertStringNotContainsString('card_payload_encrypted', $this->db->mobile_queries[1]['query']);
	}

	public function test_mobile_detail_is_non_enumerable_outside_allocated_group_and_keeps_missing_preview_visible(): void {
		$this->db->mobile_rows = array(
			$this->mobileRow(
				array(
					'territory_id' => 'territory-group-8',
					'allocation_type' => 'service_group',
					'allocation_group_id' => 8,
					'allocation_group_label' => 'Group 8',
				)
			),
			$this->mobileRow(
				array(
					'territory_id' => 'territory-group-7',
					'allocation_type' => 'service_group',
					'allocation_group_id' => 7,
					'allocation_group_label' => 'Group 7',
				)
			),
		);

		try {
			Territory_Map_Cards::mobile_card('territory-group-8', 'allocated', array(7));
			self::fail('An out-of-group territory detail was disclosed.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
			self::assertSame('not_found', $error->error_code());
		}

		$detail = Territory_Map_Cards::mobile_card('territory-group-7', 'allocated', array(7));
		self::assertNull($detail['mapCard']);
		self::assertSame(array(), $detail['highlightedRoads']);
		self::assertFalse($detail['hasPreview']);

		try {
			Territory_Map_Cards::mobile_card_preview('territory-group-7', 'allocated', array(7));
			self::fail('A territory without a preview returned binary content.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
			self::assertSame('not_found', $error->error_code());
		}
	}

	public function test_congregation_manager_can_create_reveal_and_delete_an_unassigned_card(): void {
		$this->db->territory = array('id' => 'territory-unassigned', 'group_id' => null, 'status' => 'active', 'is_exception' => 0);

		$empty = Territory_Map_Cards::get('territory-unassigned');
		self::assertNull($empty['groupId']);
		self::assertNull($empty['renderedImageDataUrl']);

		$image = $this->jpeg(1600, 800);
		$saved = Territory_Map_Cards::put(
			'territory-unassigned',
			array(
				'renderedImageDataUrl' => 'data:image/jpeg;base64,' . base64_encode($image),
				'editorMetadata' => $this->metadata(),
				'rendererRevision' => Territory_Map_Cards::RENDERER_REVISION,
			)
		);
		self::assertNull($saved['groupId']);
		self::assertSame(Territory_Map_Cards::RENDERER_REVISION, $saved['rendererRevision']);
		self::assertNull($this->db->card['group_id']);
		self::assertSame($image, Crypto::decrypt($this->db->card['rendered_image_encrypted'], 'territory.map_card.image', 'territory-unassigned', null));
		self::assertSame('territory.map_card.update', $this->db->audit_rows[1]['action_name']);
		self::assertSame(
			array(
				'created' => true,
				'byte_size' => strlen($image),
				'geometry_synced' => true,
				'renderer_revision' => Territory_Map_Cards::RENDERER_REVISION,
			),
			json_decode((string) $this->db->audit_rows[1]['metadata'], true, 8, JSON_THROW_ON_ERROR)
		);

		$revealed = Territory_Map_Cards::get('territory-unassigned');
		self::assertNull($revealed['groupId']);
		self::assertSame(Territory_Map_Cards::RENDERER_REVISION, $revealed['rendererRevision']);
		self::assertSame('data:image/jpeg;base64,' . base64_encode($image), $revealed['renderedImageDataUrl']);

		Territory_Map_Cards::delete('territory-unassigned');
		self::assertNull($this->db->card);
	}

	public function test_partial_group_manager_cannot_access_an_unassigned_card(): void {
		$this->db->territory = array('id' => 'territory-unassigned', 'group_id' => null, 'status' => 'active', 'is_exception' => 0);
		$this->db->active_group_ids = array(7, 8);

		try {
			Territory_Map_Cards::get('territory-unassigned');
			self::fail('A partial group manager accessed an unassigned card.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
			self::assertSame('congregation_scope_required', $error->error_code());
		}
		self::assertCount(0, $this->db->audit_rows);
	}

	public function test_assignment_holder_reveal_returns_only_the_local_image(): void {
		$image = $this->jpeg(1600, 800);
		$this->db->card = array_merge(
			array('territory_id' => 'territory-7'),
			$this->invoke('storage_values', 'territory-7', 7, $image, $this->metadata(), '2030-01-01 00:00:00', 990701)
		);

		$result = Territory_Map_Cards::assigned_card_image('assignment-7', 'territory-7', 7);

		self::assertIsArray($result);
		self::assertSame('data:image/jpeg;base64,' . base64_encode($image), $result['renderedImageDataUrl']);
		self::assertSame($this->metadata()['boundarySections'], $result['boundarySections']);
		self::assertSame($this->metadata()['boundarySections'][0], $result['boundary']);
		self::assertSame($this->metadata()['highlights'], $result['highlights']);
		self::assertSame('2030-01-01T00:00:00Z', $result['capturedAt']);
		self::assertArrayNotHasKey('editorMetadata', $result);
		self::assertArrayNotHasKey('view', $result);
		self::assertArrayNotHasKey('attribution', $result);
		self::assertSame('territory.assigned_map_card.reveal', $this->db->audit_rows[0]['action_name']);
	}

	public function test_assignment_access_is_independent_of_static_map_encryption_scope(): void {
		$image = $this->jpeg(1600, 800);
		foreach (array(8, null) as $staticScope) {
			$this->db->territory = array('id' => 'territory-7', 'group_id' => $staticScope, 'status' => 'active', 'is_exception' => 0);
			$this->db->card = array_merge(
				array('territory_id' => 'territory-7'),
				$this->invoke('storage_values', 'territory-7', $staticScope, $image, $this->metadata(), '2030-01-01 00:00:00', 990701)
			);

			$result = Territory_Map_Cards::assigned_card_image('assignment-7', 'territory-7', 7);

			self::assertIsArray($result);
			self::assertSame('data:image/jpeg;base64,' . base64_encode($image), $result['renderedImageDataUrl']);
		}

		$query = $this->db->assigned_queries[0]['query'];
		self::assertStringContainsString('INNER JOIN %i t ON t.id = a.territory_id', $query);
		self::assertStringNotContainsString('t.group_id = a.group_id', $query);
		self::assertStringContainsString('c.group_id <=> t.group_id', $query);
	}

	public function test_assignment_holder_reveal_returns_every_boundary_section_without_a_lossy_singular_alias(): void {
		$image = $this->jpeg(1600, 800);
		$metadata = $this->multipartMetadata();
		$this->db->card = array_merge(
			array('territory_id' => 'territory-7'),
			$this->invoke('storage_values', 'territory-7', 7, $image, $metadata, '2030-01-01 00:00:00', 990701)
		);

		$result = Territory_Map_Cards::assigned_card_image('assignment-7', 'territory-7', 7);

		self::assertIsArray($result);
		self::assertSame($metadata['boundarySections'], $result['boundarySections']);
		self::assertCount(2, $result['boundarySections']);
		self::assertArrayNotHasKey('boundary', $result);
		self::assertArrayNotHasKey('editorMetadata', $result);
	}

	public function test_group_overseer_reveals_a_saved_card_allocated_to_their_authorized_group(): void {
		$image = $this->jpeg(1600, 800);
		$this->db->assigned_assignee_type = 'group';
		$this->db->assigned_overseer_user_id = null;
		$this->db->card = array_merge(
			array('territory_id' => 'territory-7'),
			$this->invoke('storage_values', 'territory-7', 7, $image, $this->metadata(), '2030-01-01 00:00:00', 990701)
		);
		$GLOBALS['clm_test_users'][990701] = new WP_User(
			990701,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array_fill_keys(Capabilities::overseer_defaults(), true)
		);

		$result = Territory_Map_Cards::assigned_card_image('assignment-7', 'territory-7', 7);

		self::assertIsArray($result);
		self::assertSame('data:image/jpeg;base64,' . base64_encode($image), $result['renderedImageDataUrl']);
		self::assertSame('territory.assigned_map_card.reveal', $this->db->audit_rows[0]['action_name']);
		self::assertStringContainsString(
			"((a.assignee_type = 'overseer' AND a.overseer_user_id = %d) OR a.assignee_type = 'group')",
			$this->db->assigned_queries[0]['query']
		);
		self::assertSame(990701, $this->db->assigned_queries[0]['args'][7]);
	}

	public function test_saved_boundary_references_are_authorized_minimized_and_legacy_compatible(): void {
		$multipart = $this->multipartMetadata();
		$legacy_v2 = $this->legacyMetadata(2);
		$this->db->boundary_reference_rows = array(
			array(
				'territory_id' => 'territory-7',
				'group_id' => 7,
				'number' => 7,
				'locality' => 'Knoll East',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($multipart, 'territory.map_card.payload', 'territory-7', 7),
			),
			array(
				'territory_id' => 'territory-8',
				'group_id' => 7,
				'number' => 8,
				'locality' => 'Knoll West',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($legacy_v2, 'territory.map_card.payload', 'territory-8', 7),
			),
			array(
				'territory_id' => 'territory-unassigned',
				'group_id' => null,
				'number' => 9,
				'locality' => 'Universal',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($multipart, 'territory.map_card.payload', 'territory-unassigned', null),
			),
		);

		$result = Territory_Map_Cards::boundary_references();

		self::assertSame(
			array('territoryId', 'number', 'locality', 'boundarySections'),
			array_keys($result[0])
		);
		self::assertSame($multipart['boundarySections'], $result[0]['boundarySections']);
		self::assertSame(array($legacy_v2['boundary']), $result[1]['boundarySections']);
		self::assertSame($multipart['boundarySections'], $result[2]['boundarySections']);
		self::assertArrayNotHasKey('renderedImageDataUrl', $result[0]);
		self::assertArrayNotHasKey('highlights', $result[0]);
		self::assertArrayNotHasKey('roadLabels', $result[0]);
		self::assertArrayNotHasKey('view', $result[0]);
		self::assertCount(1, $this->db->boundary_reference_queries);
		$query = $this->db->boundary_reference_queries[0]['query'];
		self::assertStringContainsString('c.card_payload_encrypted', $query);
		self::assertStringNotContainsString('rendered_image_encrypted', $query);
		self::assertStringContainsString('t.group_id <=> c.group_id', $query);
		self::assertStringContainsString('t.group_id IS NULL', $query);
		self::assertStringContainsString('LIMIT 501', $query);
		self::assertSame('territory.map_card.boundary_references.reveal', $this->db->audit_rows[0]['action_name']);
		$audit_metadata = json_decode((string) $this->db->audit_rows[0]['metadata'], true, 8, JSON_THROW_ON_ERROR);
		self::assertSame(15, $audit_metadata['point_count']);
		self::assertArrayNotHasKey('include_road_labels', $audit_metadata);
		self::assertArrayNotHasKey('road_label_count', $audit_metadata);
	}

	public function test_partial_group_boundary_reference_query_excludes_unassigned_cards(): void {
		$this->db->active_group_ids = array(7, 8);
		$this->db->boundary_reference_rows = array(
			array(
				'territory_id' => 'territory-7',
				'group_id' => 7,
				'number' => 7,
				'locality' => 'Knoll East',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($this->metadata(), 'territory.map_card.payload', 'territory-7', 7),
			),
		);

		$result = Territory_Map_Cards::boundary_references();

		self::assertCount(1, $result);
		self::assertSame('territory-7', $result[0]['territoryId']);
		self::assertCount(1, $this->db->boundary_reference_queries);
		self::assertStringNotContainsString('t.group_id IS NULL', $this->db->boundary_reference_queries[0]['query']);
	}

	public function test_saved_boundary_reference_route_is_manager_only_and_read_only(): void {
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString("'/territories/map-card-boundaries'", $routes);
		self::assertMatchesRegularExpression(
			"#/territories/map-card-boundaries'.*?'GET'.*?'clm_manage_territories'.*?Territory_Map_Cards::boundary_references\(#s",
			$routes
		);
		self::assertStringNotContainsString('includeRoadLabels', $routes);
	}

	public function test_saved_boundary_references_fail_closed_on_scope_session_and_audit_failures(): void {
		$this->db->boundary_reference_rows = array(
			array(
				'territory_id' => 'territory-8',
				'group_id' => 8,
				'number' => 8,
				'locality' => 'Out of scope',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => 'must-not-be-decrypted',
			),
		);
		try {
			Territory_Map_Cards::boundary_references();
			self::fail('An out-of-scope saved boundary reference was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('invalid ownership', $error->getMessage());
		}
		self::assertCount(0, $this->db->audit_rows);

		$GLOBALS['clm_test_session_token'] = '';
		try {
			Territory_Map_Cards::boundary_references();
			self::fail('Saved boundary references were revealed without a browser session.');
		} catch (Sensitive_Domain_Error) {
			self::assertCount(0, $this->db->audit_rows);
		}

		$GLOBALS['clm_test_session_token'] = 'territory-map-card-browser-session';
		$this->db->boundary_reference_rows = array(
			array(
				'territory_id' => 'territory-7',
				'group_id' => 7,
				'number' => 7,
				'locality' => 'Knoll East',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($this->metadata(), 'territory.map_card.payload', 'territory-7', 7),
			),
		);
		$this->db->fail_audit_insert = true;
		try {
			Territory_Map_Cards::boundary_references();
			self::fail('Saved boundary references were revealed without their mandatory audit event.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit trail', $error->getMessage());
		}
	}

	public function test_saved_boundary_reference_card_cap_is_checked_before_decryption(): void {
		$row = array(
			'territory_id' => 'territory-7',
			'group_id' => 7,
			'number' => 7,
			'locality' => 'Knoll East',
			'territory_type' => 'house_to_house',
			'card_payload_encrypted' => 'must-not-be-decrypted',
		);
		$this->db->boundary_reference_rows = array_fill(0, 501, $row);

		try {
			Territory_Map_Cards::boundary_references();
			self::fail('The 501st saved boundary reference reached decryption.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('list_limit_exceeded', $error->error_code());
		}
		self::assertCount(0, $this->db->audit_rows);
	}

	public function test_saved_boundary_references_extract_v1_empty_v2_legacy_and_v3_to_v5_multipart_boundaries(): void {
		$v1_empty = $this->legacyMetadata(1);
		$v1_empty['boundary'] = array();

		$v2_legacy = $this->legacyMetadata(2);

		$v3_multipart = $this->legacyMetadata(3);
		$v3_multipart['boundarySections'] = $this->multipartMetadata()['boundarySections'];

		$v4_multipart = $this->multipartMetadata();

		$v5_multipart = $this->multipartMetadata();
		$v5_multipart['version'] = 5;
		$v5_multipart['view']['zoom'] = 14.25;

		$this->db->boundary_reference_rows = array(
			array(
				'territory_id' => 'territory-v1',
				'group_id' => 7,
				'number' => 1,
				'locality' => 'Legacy V1 Empty',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($v1_empty, 'territory.map_card.payload', 'territory-v1', 7),
			),
			array(
				'territory_id' => 'territory-v2',
				'group_id' => 7,
				'number' => 2,
				'locality' => 'Legacy V2',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($v2_legacy, 'territory.map_card.payload', 'territory-v2', 7),
			),
			array(
				'territory_id' => 'territory-v3',
				'group_id' => 7,
				'number' => 3,
				'locality' => 'Multipart V3',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($v3_multipart, 'territory.map_card.payload', 'territory-v3', 7),
			),
			array(
				'territory_id' => 'territory-v4',
				'group_id' => 7,
				'number' => 4,
				'locality' => 'Multipart V4',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($v4_multipart, 'territory.map_card.payload', 'territory-v4', 7),
			),
			array(
				'territory_id' => 'territory-v5',
				'group_id' => 7,
				'number' => 5,
				'locality' => 'Multipart V5',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($v5_multipart, 'territory.map_card.payload', 'territory-v5', 7),
			),
		);

		$result = Territory_Map_Cards::boundary_references();

		self::assertCount(5, $result);
		self::assertSame(array(), $result[0]['boundarySections']);
		self::assertSame(array($v2_legacy['boundary']), $result[1]['boundarySections']);
		self::assertSame($v3_multipart['boundarySections'], $result[2]['boundarySections']);
		self::assertSame($v4_multipart['boundarySections'], $result[3]['boundarySections']);
		self::assertSame($v5_multipart['boundarySections'], $result[4]['boundarySections']);
		self::assertCount(1, $this->db->audit_rows);
		$audit_metadata = json_decode((string) $this->db->audit_rows[0]['metadata'], true, 8, JSON_THROW_ON_ERROR);
		self::assertSame(5, $audit_metadata['count']);
		self::assertSame(21, $audit_metadata['point_count']);
	}

	public function test_saved_boundary_references_reject_malformed_boundaries_and_invalid_versions(): void {
		$invalid_coord = $this->metadata();
		$invalid_coord['boundarySections'][0][0]['lat'] = 91.0;

		$too_few_v4 = $this->metadata();
		$too_few_v4['boundarySections'][0] = array_slice($too_few_v4['boundarySections'][0], 0, 2);

		$too_few_v1 = $this->legacyMetadata(1);
		$too_few_v1['boundary'] = array_slice($too_few_v1['boundary'], 0, 2);

		$empty_v3 = $this->legacyMetadata(3);
		$empty_v3['boundarySections'] = array();

		$too_many_sections = $this->metadata();
		$too_many_sections['boundarySections'] = array_fill(0, 21, $this->metadata()['boundarySections'][0]);

		$too_many_points = $this->metadata();
		$too_many_points['boundarySections'] = $this->boundarySections(2, 1001);

		$version_zero = $this->metadata();
		$version_zero['version'] = 0;

		$version_six = $this->metadata();
		$version_six['version'] = 6;

		$cases = array(
			'invalid coordinate' => $invalid_coord,
			'v4 fewer than 3 points' => $too_few_v4,
			'v1 fewer than 3 points' => $too_few_v1,
			'v3 empty boundarySections' => $empty_v3,
			'more than 20 sections' => $too_many_sections,
			'more than 1000 points' => $too_many_points,
			'version 0' => $version_zero,
			'version 6' => $version_six,
		);

		foreach ($cases as $label => $payload) {
			$this->db->audit_rows = array();
			$this->db->boundary_reference_rows = array(
				array(
					'territory_id' => 'territory-7',
					'group_id' => 7,
					'number' => 7,
					'locality' => 'Malformed',
					'territory_type' => 'house_to_house',
					'card_payload_encrypted' => Security::encrypt_json($payload, 'territory.map_card.payload', 'territory-7', 7),
				),
			);
			try {
				Territory_Map_Cards::boundary_references();
				self::fail("Malformed boundary case ({$label}) was accepted.");
			} catch (Domain_Error) {
				self::assertCount(0, $this->db->audit_rows, $label);
			}
		}

		// Mis-scoped ciphertext must still fail authenticated decryption before boundary parsing.
		$this->db->audit_rows = array();
		$this->db->boundary_reference_rows = array(
			array(
				'territory_id' => 'territory-7',
				'group_id' => 7,
				'number' => 7,
				'locality' => 'Wrong AAD',
				'territory_type' => 'house_to_house',
				'card_payload_encrypted' => Security::encrypt_json($this->metadata(), 'territory.map_card.payload', 'territory-other', 7),
			),
		);
		try {
			Territory_Map_Cards::boundary_references();
			self::fail('Ciphertext bound to another territory was accepted.');
		} catch (CryptoException) {
			self::assertCount(0, $this->db->audit_rows);
		}
	}

	public function test_saved_boundary_references_return_rings_from_a_card_the_editor_would_refuse(): void {
		// Deliberately lenient: the overlay read checks only the rings themselves
		// (count, points, coordinate keys and ranges). A stored row that the full
		// normaliser refuses for another reason still gives its rings, so one odd
		// card does not blank every reference overlay.
		$crossing_ring = array(
			array('lat' => -29.85, 'lng' => 10.87),
			array('lat' => -29.84, 'lng' => 10.89),
			array('lat' => -29.85, 'lng' => 10.89),
			array('lat' => -29.84, 'lng' => 10.87),
		);
		$payload = $this->metadata();
		$payload['boundarySections'] = array($crossing_ring);
		$payload['attribution'] = 'Map data';
		$payload['unexpected'] = 'extra key';
		$row = array(
			'territory_id' => 'territory-7',
			'group_id' => 7,
			'number' => 7,
			'locality' => 'Lenient',
			'territory_type' => 'house_to_house',
			'card_payload_encrypted' => Security::encrypt_json($payload, 'territory.map_card.payload', 'territory-7', 7),
		);
		$this->db->boundary_reference_rows = array($row);

		$result = Territory_Map_Cards::boundary_references();

		self::assertCount(1, $result);
		self::assertSame('territory-7', $result[0]['territoryId']);
		self::assertSame(array($crossing_ring), $result[0]['boundarySections']);
		self::assertCount(1, $this->db->audit_rows);
		$audit_metadata = json_decode((string) $this->db->audit_rows[0]['metadata'], true, 8, JSON_THROW_ON_ERROR);
		self::assertSame(1, $audit_metadata['count']);
		self::assertSame(4, $audit_metadata['point_count']);

		// The full read used by the editor still refuses the same stored payload.
		$stored_metadata = new \ReflectionMethod(Territory_Map_Cards::class, 'decrypt_metadata');
		try {
			$stored_metadata->invoke(null, $row, 7);
			self::fail('The full metadata read accepted a payload it should refuse.');
		} catch (Domain_Error) {
			self::assertCount(1, $this->db->audit_rows);
		}
	}

	public function test_put_still_rejects_self_intersecting_boundary_polygons(): void {
		$metadata = $this->metadata();
		$metadata['boundarySections'] = array(
			array(
				array('lat' => -29.85, 'lng' => 10.87),
				array('lat' => -29.84, 'lng' => 10.89),
				array('lat' => -29.85, 'lng' => 10.89),
				array('lat' => -29.84, 'lng' => 10.87),
			),
		);

		try {
			Territory_Map_Cards::put(
				'territory-7',
				array(
					'renderedImageDataUrl' => 'data:image/jpeg;base64,' . base64_encode($this->jpeg(1600, 800)),
					'editorMetadata' => $metadata,
					'rendererRevision' => Territory_Map_Cards::RENDERER_REVISION,
				)
			);
			self::fail('A self-intersecting boundary polygon was accepted by put().');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('must not self-intersect', $error->getMessage());
			self::assertNull($this->db->card);
			self::assertCount(0, $this->db->audit_rows);
		}
	}

	public function test_saved_card_reveal_rejects_another_users_direct_assignment(): void {
		$this->db->assigned_overseer_user_id = 990702;

		try {
			Territory_Map_Cards::assigned_card_image('assignment-7', 'territory-7', 7);
			self::fail('Another user\'s direct territory assignment was revealed.');
		} catch (Domain_Error $error) {
			self::assertSame('not_found', $error->error_code());
			self::assertSame(404, $error->status());
			self::assertCount(0, $this->db->audit_rows);
		}
	}

	public function test_group_allocated_card_reveal_still_requires_authoritative_group_scope(): void {
		$this->db->assigned_assignee_type = 'group';
		$this->db->assigned_group_id = 8;
		$this->db->assigned_territory_id = 'territory-8';
		$this->db->territory = array('id' => 'territory-8', 'group_id' => 8, 'status' => 'active', 'is_exception' => 0);

		try {
			Territory_Map_Cards::assigned_card_image('assignment-7', 'territory-8', 8);
			self::fail('A group allocation outside the current account\'s authoritative scope was revealed.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
			self::assertSame(403, $error->status());
			self::assertCount(0, $this->db->audit_rows);
		}
	}

	public function test_manager_projection_exposes_the_same_canonical_capture_timestamp(): void {
		$image = $this->jpeg(1600, 800);
		$this->db->card = array_merge(
			array(
				'territory_id' => 'territory-7',
				'created_by' => 990701,
				'created_at' => '2029-12-31 23:59:59',
			),
			$this->invoke('storage_values', 'territory-7', 7, $image, $this->metadata(), '2030-01-02 03:04:05', 990701)
		);

		$result = Territory_Map_Cards::get('territory-7');

		self::assertSame('2030-01-02T03:04:05Z', $result['capturedAt']);
		self::assertSame('2030-01-02 03:04:05', $result['updatedAt']);
		self::assertSame(Territory_Map_Cards::RENDERER_REVISION, $result['rendererRevision']);
	}

	public function test_legacy_malformed_or_image_mismatched_provenance_does_not_hide_a_readable_card(): void {
		$image = $this->jpeg(1600, 800);
		$metadata = $this->metadata();
		$base = array_merge(
			array(
				'territory_id' => 'territory-7',
				'created_by' => 990701,
				'created_at' => '2029-12-31 23:59:59',
			),
			$this->invoke('storage_values', 'territory-7', 7, $image, $metadata, '2030-01-02 03:04:05', 990701)
		);
		$cases = array(
			'legacy missing provenance' => null,
			'malformed provenance' => 'not-a-renderer-provenance',
			'image-mismatched provenance' => $this->invoke(
				'renderer_provenance',
				'territory-7',
				'different plaintext image bytes',
				Territory_Map_Cards::RENDERER_REVISION
			),
			'territory-mismatched provenance' => $this->invoke(
				'renderer_provenance',
				'territory-other',
				$image,
				Territory_Map_Cards::RENDERER_REVISION
			),
		);

		foreach ($cases as $label => $provenance) {
			$this->db->card = $base;
			if (null === $provenance) {
				unset($this->db->card['renderer_provenance']);
			} else {
				$this->db->card['renderer_provenance'] = $provenance;
			}

			$result = Territory_Map_Cards::get('territory-7');

			self::assertNull($result['rendererRevision'], $label);
			self::assertSame('data:image/jpeg;base64,' . base64_encode($image), $result['renderedImageDataUrl'], $label);
			self::assertSame($metadata['highlights'], $result['editorMetadata']['highlights'], $label);
		}
	}

	public function test_manager_projection_adds_a_legacy_boundary_alias_only_for_one_section(): void {
		$image = $this->jpeg(1600, 800);
		$single = $this->metadata();
		$this->db->card = array_merge(
			array(
				'territory_id' => 'territory-7',
				'created_by' => 990701,
				'created_at' => '2030-01-01 00:00:00',
			),
			$this->invoke('storage_values', 'territory-7', 7, $image, $single, '2030-01-02 03:04:05', 990701)
		);

		$single_result = Territory_Map_Cards::get('territory-7');
		self::assertSame($single['boundarySections'], $single_result['editorMetadata']['boundarySections']);
		self::assertSame($single['boundarySections'][0], $single_result['editorMetadata']['boundary']);
		$stored = Security::decrypt_json($this->db->card['card_payload_encrypted'], 'territory.map_card.payload', 'territory-7', 7);
		self::assertArrayNotHasKey('boundary', $stored);

		$multipart = $this->multipartMetadata();
		$this->db->card = array_merge(
			array(
				'territory_id' => 'territory-7',
				'created_by' => 990701,
				'created_at' => '2030-01-01 00:00:00',
			),
			$this->invoke('storage_values', 'territory-7', 7, $image, $multipart, '2030-01-02 03:04:05', 990701)
		);

		$multipart_result = Territory_Map_Cards::get('territory-7');
		self::assertSame($multipart['boundarySections'], $multipart_result['editorMetadata']['boundarySections']);
		self::assertArrayNotHasKey('boundary', $multipart_result['editorMetadata']);

		$empty_legacy = $this->legacyMetadata(2);
		$empty_legacy['boundary'] = array();
		$empty_legacy['highlights'] = array();
		$this->db->card = array_merge(
			array(
				'territory_id' => 'territory-7',
				'created_by' => 990701,
				'created_at' => '2030-01-01 00:00:00',
			),
			$this->invoke('storage_values', 'territory-7', 7, $image, $empty_legacy, '2030-01-02 03:04:05', 990701)
		);

		$empty_result = Territory_Map_Cards::get('territory-7');
		self::assertSame(array(), $empty_result['editorMetadata']['boundarySections']);
		self::assertArrayNotHasKey('boundary', $empty_result['editorMetadata']);
	}

	public function test_browser_session_and_group_scope_guards_are_behaviorally_enforced(): void {
		$GLOBALS['clm_test_session_token'] = '';
		try {
			Territory_Map_Cards::get('territory-7');
			self::fail('A map card was revealed without a current browser session.');
		} catch (Sensitive_Domain_Error) {
			self::assertCount(0, $this->db->audit_rows);
		}

		$GLOBALS['clm_test_session_token'] = 'territory-map-card-browser-session';
		$this->db->territory['group_id'] = 8;
		try {
			Territory_Map_Cards::get('territory-7');
			self::fail('A map card outside the manager group scope was revealed.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
			self::assertCount(0, $this->db->audit_rows);
		}
	}

	public function test_mandatory_audit_failures_block_reveal_and_roll_back_write(): void {
		$this->db->fail_audit_insert = true;
		try {
			Territory_Map_Cards::get('territory-7');
			self::fail('A map card reveal succeeded without its mandatory audit event.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit trail', $error->getMessage());
		}

		try {
			Territory_Map_Cards::put(
				'territory-7',
				array(
					'renderedImageDataUrl' => 'data:image/jpeg;base64,' . base64_encode($this->jpeg(1600, 800)),
					'editorMetadata' => $this->metadata(),
					'rendererRevision' => Territory_Map_Cards::RENDERER_REVISION,
				)
			);
			self::fail('A map card write committed without its mandatory audit event.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit trail', $error->getMessage());
		}
		self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $this->db->transaction_queries);
	}

	public function test_export_size_is_preflighted_before_any_saved_card_is_decrypted(): void {
		$ids = array();
		for ($index = 1; $index <= 13; ++$index) {
			$id = 'territory-' . $index;
			$ids[] = $id;
			$this->db->export_rows[] = array(
				'territory_id' => $id,
				'group_id' => 7,
				'number' => $index,
				'locality' => 'Locality ' . $index,
				'territory_type' => 'house_to_house',
				'rendered_image_encrypted' => 'must-not-be-decrypted',
				'byte_size' => 2_000_000,
			);
		}
		$this->db->export_rows = array_reverse($this->db->export_rows);

		try {
			Territory_Map_Cards::export_sources($ids, 7);
			self::fail('An oversized saved-map selection reached decryption.');
		} catch (Domain_Error $error) {
			self::assertSame(413, $error->status());
			self::assertSame('too_large', $error->error_code());
			self::assertStringContainsString('Territory 13 (territory-13)', $error->getMessage());
			self::assertStringContainsString('Select fewer territories', $error->getMessage());
		}
	}

	public function test_export_source_exposes_capture_time_without_decrypting_editor_metadata(): void {
		$image = $this->jpeg(1600, 800);
		$this->db->export_rows = array(
			array_merge(
				array(
					'territory_id' => 'territory-7',
					'group_id' => 7,
					'number' => 7,
					'locality' => 'North',
					'territory_type' => 'house_to_house',
					'geometry_encrypted' => null,
					'coordinates' => null,
					'highlighted_roads' => null,
					'card_captured_at' => '2030-01-02 03:04:05',
				),
				$this->invoke('storage_values', 'territory-7', 7, $image, $this->metadata(), '2030-01-02 03:04:05', 990701)
			),
		);

		$result = Territory_Map_Cards::export_sources(array('territory-7'), 7);

		self::assertSame($image, $result[0]['renderedJpeg']);
		self::assertSame('2030-01-02T03:04:05Z', $result[0]['capturedAt']);
		self::assertArrayNotHasKey('editorMetadata', $result[0]);
		self::assertStringContainsString('LIMIT %d', $this->db->export_queries[0]['query']);
		self::assertSame(
			array('wp_clm_territories', 'wp_clm_territory_map_cards', 7, 'territory-7', Territory_Card_Export::MAX_CARDS + 1),
			$this->db->export_queries[0]['args']
		);
	}

	public function test_all_card_export_combines_active_mixed_static_scopes_with_each_rows_own_aad(): void {
		$this->db->active_group_ids = array(7, 8);
		$this->db->user_group_ids = array(7, 8);
		Access::refresh_user_groups(990701);
		$static_image = $this->jpeg(1600, 800);
		$global_image = $this->jpeg(1600, 800);
		$this->db->export_rows = array(
			array_merge(
				array(
					'territory_id' => 'territory-static',
					'status' => 'active',
					'is_exception' => 0,
					'active_static_group_id' => 7,
					'number' => 2,
					'locality' => 'Static scope',
					'territory_type' => 'house_to_house',
					'geometry_encrypted' => null,
					'coordinates' => null,
					'highlighted_roads' => null,
					'card_captured_at' => '2030-01-02 03:04:05',
				),
				$this->invoke('storage_values', 'territory-static', 7, $static_image, $this->metadata(), '2030-01-02 03:04:05', 990701)
			),
			array_merge(
				array(
					'territory_id' => 'territory-global',
					'status' => 'active',
					'is_exception' => 0,
					'active_static_group_id' => null,
					'number' => 1,
					'locality' => 'Congregation scope',
					'territory_type' => 'house_to_house',
					'geometry_encrypted' => null,
					'coordinates' => null,
					'highlighted_roads' => null,
					'card_captured_at' => '2030-01-02 03:04:05',
				),
				$this->invoke('storage_values', 'territory-global', null, $global_image, $this->metadata(), '2030-01-02 03:04:05', 990701)
			),
		);

		$result = Territory_Map_Cards::export_sources_for_congregation(array('territory-global', 'territory-static'));

		self::assertSame(array('territory-global', 'territory-static'), array_column($result, 'territoryId'));
		self::assertSame(array(null, 7), array_column($result, 'groupId'));
		self::assertSame($global_image, $result[0]['renderedJpeg']);
		self::assertSame($static_image, $result[1]['renderedJpeg']);
		self::assertCount(1, $this->db->export_queries);
		$query = $this->db->export_queries[0];
		self::assertStringContainsString('c.group_id <=> t.group_id', $query['query']);
		self::assertStringContainsString("t.status = 'active'", $query['query']);
		self::assertStringContainsString('t.is_exception = 0', $query['query']);
		self::assertStringContainsString('g.active = 1 AND g.deleted_at IS NULL', $query['query']);
		self::assertStringNotContainsString('allocation_type', $query['query']);
		self::assertStringContainsString('LIMIT %d', $query['query']);
		self::assertSame(
			array('wp_clm_territories', 'wp_clm_territory_map_cards', 'wp_clm_groups', 'territory-global', 'territory-static', Territory_Card_Export::MAX_CARDS + 1),
			$query['args']
		);
	}

	public function test_all_card_export_fails_closed_for_an_inactive_static_scope(): void {
		$this->db->active_group_ids = array(7);
		$this->db->user_group_ids = array(7);
		Access::refresh_user_groups(990701);
		$this->db->export_rows = array(
			array(
				'territory_id' => 'territory-static',
				'group_id' => 7,
				'status' => 'active',
				'is_exception' => 0,
				'active_static_group_id' => null,
				'number' => 2,
				'locality' => 'Inactive static scope',
				'territory_type' => 'house_to_house',
				'rendered_image_encrypted' => 'must-not-be-decrypted',
				'byte_size' => 100,
			),
		);

		try {
			Territory_Map_Cards::export_sources_for_congregation(array('territory-static'));
			self::fail('An inactive static scope reached all-card decryption.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
		}
	}

	public function test_all_card_export_requires_every_active_static_scope(): void {
		$this->db->active_group_ids = array(7, 8);
		$this->db->user_group_ids = array(7);
		Access::refresh_user_groups(990701);

		try {
			Territory_Map_Cards::export_sources_for_congregation(array('territory-static'));
			self::fail('A partial-scope manager started an all-card export.');
		} catch (Domain_Error $error) {
			self::assertSame('congregation_scope_required', $error->error_code());
		}
		self::assertCount(0, $this->db->export_queries);
	}

	public function test_responsible_group_export_combines_mixed_static_scopes_with_each_rows_own_aad(): void {
		$this->db->active_group_ids = array(5, 7);
		$this->db->user_group_ids = array(5, 7);
		Access::refresh_user_groups(990701);
		$static_image = $this->jpeg(1600, 800);
		$global_image = $this->jpeg(1600, 800);
		$this->db->export_rows = array(
			array_merge(
				array(
					'territory_id' => 'territory-static',
					'allocation_type' => 'service_group',
					'allocation_group_id' => 5,
					'status' => 'active',
					'is_exception' => 0,
					'active_static_group_id' => 7,
					'number' => 2,
					'locality' => 'Static scope',
					'territory_type' => 'house_to_house',
					'geometry_encrypted' => null,
					'coordinates' => null,
					'highlighted_roads' => null,
					'card_captured_at' => '2030-01-02 03:04:05',
				),
				$this->invoke('storage_values', 'territory-static', 7, $static_image, $this->metadata(), '2030-01-02 03:04:05', 990701)
			),
			array_merge(
				array(
					'territory_id' => 'territory-global',
					'allocation_type' => 'service_group',
					'allocation_group_id' => 5,
					'status' => 'active',
					'is_exception' => 0,
					'active_static_group_id' => null,
					'number' => 1,
					'locality' => 'Congregation scope',
					'territory_type' => 'house_to_house',
					'geometry_encrypted' => null,
					'coordinates' => null,
					'highlighted_roads' => null,
					'card_captured_at' => '2030-01-02 03:04:05',
				),
				$this->invoke('storage_values', 'territory-global', null, $global_image, $this->metadata(), '2030-01-02 03:04:05', 990701)
			),
		);

		$result = Territory_Map_Cards::export_sources_for_allocation(array('territory-global', 'territory-static'), 5);

		self::assertSame(array('territory-global', 'territory-static'), array_column($result, 'territoryId'));
		self::assertSame(array(null, 7), array_column($result, 'groupId'));
		self::assertSame(array(5, 5), array_column($result, 'allocationGroupId'));
		self::assertSame($global_image, $result[0]['renderedJpeg']);
		self::assertSame($static_image, $result[1]['renderedJpeg']);
		self::assertCount(1, $this->db->export_queries);
		$query = $this->db->export_queries[0];
		self::assertStringContainsString('c.group_id <=> t.group_id', $query['query']);
		self::assertStringContainsString("t.allocation_type = 'service_group'", $query['query']);
		self::assertStringContainsString('t.allocation_group_id = %d', $query['query']);
		self::assertStringContainsString("t.status = 'active'", $query['query']);
		self::assertStringContainsString('t.is_exception = 0', $query['query']);
		self::assertStringContainsString('g.active = 1 AND g.deleted_at IS NULL', $query['query']);
		self::assertStringContainsString('LIMIT %d', $query['query']);
		self::assertSame(
			array('wp_clm_territories', 'wp_clm_territory_map_cards', 'wp_clm_groups', 5, 'territory-global', 'territory-static', Territory_Card_Export::MAX_CARDS + 1),
			$query['args']
		);
	}

	public function test_responsible_group_export_fails_closed_when_static_scope_is_inactive(): void {
		$this->db->active_group_ids = array(5, 7);
		$this->db->user_group_ids = array(5, 7);
		Access::refresh_user_groups(990701);
		$this->db->export_rows = array(
			array(
				'territory_id' => 'territory-static',
				'group_id' => 7,
				'allocation_type' => 'service_group',
				'allocation_group_id' => 5,
				'status' => 'active',
				'is_exception' => 0,
				'active_static_group_id' => null,
				'number' => 2,
				'locality' => 'Inactive static scope',
				'territory_type' => 'house_to_house',
				'rendered_image_encrypted' => 'must-not-be-decrypted',
				'byte_size' => 100,
			),
		);

		try {
			Territory_Map_Cards::export_sources_for_allocation(array('territory-static'), 5);
			self::fail('An inactive static scope reached map-card decryption.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
		}
	}

	public function test_responsible_group_export_requires_every_active_static_scope(): void {
		$this->db->active_group_ids = array(5, 7);
		$this->db->user_group_ids = array(5);
		Access::refresh_user_groups(990701);

		try {
			Territory_Map_Cards::export_sources_for_allocation(array('territory-static'), 5);
			self::fail('A partial-scope manager started a responsible-group batch export.');
		} catch (Domain_Error $error) {
			self::assertSame('congregation_scope_required', $error->error_code());
		}
		self::assertCount(0, $this->db->export_queries);
	}

	public function test_congregation_export_uses_null_scope_and_null_safe_card_join_without_allocation_filtering(): void {
		$image = $this->jpeg(1600, 800);
		$this->db->export_rows = array(
			array_merge(
				array(
					'territory_id' => 'territory-special',
					'group_id' => null,
					'allocation_type' => 'midweek_group',
					'number' => 30,
					'locality' => 'Midweek responsibility',
					'territory_type' => 'house_to_house',
					'geometry_encrypted' => null,
					'coordinates' => null,
					'highlighted_roads' => null,
					'card_captured_at' => '2030-01-02 03:04:05',
				),
				$this->invoke('storage_values', 'territory-special', null, $image, $this->metadata(), '2030-01-02 03:04:05', 990701)
			),
		);

		$result = Territory_Map_Cards::export_sources(array('territory-special'), null);

		self::assertNull($result[0]['groupId']);
		self::assertSame($image, $result[0]['renderedJpeg']);
		self::assertCount(1, $this->db->export_queries);
		$query = $this->db->export_queries[0];
		self::assertStringContainsString('c.group_id <=> t.group_id', $query['query']);
		self::assertStringContainsString('t.group_id IS NULL', $query['query']);
		self::assertStringNotContainsString('allocation_type', $query['query']);
		self::assertStringContainsString('LIMIT %d', $query['query']);
		self::assertSame(
			array('wp_clm_territories', 'wp_clm_territory_map_cards', 'territory-special', Territory_Card_Export::MAX_CARDS + 1),
			$query['args']
		);
	}

	public function test_special_congregation_export_decrypts_geometry_with_null_aad(): void {
		$geometry = array(
			'coordinates' => $this->metadata()['boundarySections'][0],
			'highlightedRoads' => array(
				array('name' => 'Road', 'coordinates' => $this->metadata()['highlights'][0]['points']),
			),
		);
		$this->db->export_rows = array(
			array(
				'territory_id' => 'territory-special',
				'group_id' => null,
				'allocation_type' => 'circuit_overseer',
				'number' => 31,
				'locality' => 'Circuit responsibility',
				'territory_type' => 'house_to_house',
				'geometry_encrypted' => Security::encrypt_json($geometry, 'territory.geometry', 'territory-special', null),
				'coordinates' => null,
				'highlighted_roads' => null,
				'rendered_image_encrypted' => null,
				'card_captured_at' => null,
			),
		);

		$result = Territory_Map_Cards::export_sources(array('territory-special'), null);

		self::assertNull($result[0]['renderedJpeg']);
		self::assertSame($geometry['coordinates'], $result[0]['currentGeometry']['boundary']);
		self::assertSame('Road', $result[0]['currentGeometry']['highlights'][0]['name']);
	}

	public function test_congregation_export_uses_the_shared_batch_cap_and_requires_full_scope(): void {
		$this->db->export_rows = array(
			array(
				'territory_id' => 'territory-a',
				'group_id' => null,
				'number' => 32,
				'locality' => 'Unassigned',
				'territory_type' => 'house_to_house',
				'geometry_encrypted' => null,
				'coordinates' => null,
				'highlighted_roads' => null,
				'rendered_image_encrypted' => null,
				'card_captured_at' => null,
			),
			array(
				'territory_id' => 'territory-b',
				'group_id' => null,
				'number' => 33,
				'locality' => 'Campaign',
				'territory_type' => 'house_to_house',
				'geometry_encrypted' => null,
				'coordinates' => null,
				'highlighted_roads' => null,
				'rendered_image_encrypted' => null,
				'card_captured_at' => null,
			),
		);
		$result = Territory_Map_Cards::export_sources(array('territory-a', 'territory-b'), null);
		self::assertSame(array('territory-a', 'territory-b'), array_column($result, 'territoryId'));
		self::assertSame(array(null, null), array_column($result, 'groupId'));

		foreach (array(array(), array_map(static fn(int $index): string => 'territory-' . $index, range(1, Territory_Card_Export::MAX_CARDS + 1))) as $invalid) {
			try {
					Territory_Map_Cards::export_sources($invalid, null);
					self::fail('An invalid congregation-scope batch size was accepted.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_input', $error->error_code());
			}
			try {
				Territory_Map_Cards::export_sources($invalid, 7);
				self::fail('An invalid group-scope batch size was accepted.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_input', $error->error_code());
			}
		}

		$too_many = array_map(
			static fn(int $index): string => 'territory-' . $index,
			range(1, Territory_Card_Export::MAX_CARDS + 1)
		);
		foreach (
			array(
				static fn(): array => Territory_Map_Cards::export_sources_for_congregation($too_many),
				static fn(): array => Territory_Map_Cards::export_sources_for_allocation($too_many, 7),
			) as $export
		) {
			try {
				$export();
				self::fail('A downstream export source accepted more than the shared card limit.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_input', $error->error_code());
				self::assertStringContainsString((string) Territory_Card_Export::MAX_CARDS, $error->getMessage());
			}
		}

		$this->db->active_group_ids = array(7, 8);
		try {
			Territory_Map_Cards::export_sources(array('territory-special'), null);
			self::fail('Partial group scope authorized a congregation-wide export.');
		} catch (Domain_Error $error) {
			self::assertSame('congregation_scope_required', $error->error_code());
		}
	}

	public function test_export_fallback_leniently_normalizes_legacy_geometry(): void {
		$result = $this->invoke(
			'current_geometry',
			array(
				'territory_id' => 'territory-7',
				'group_id' => 7,
				'geometry_encrypted' => null,
				'coordinates' => '[{"lat":"-29.123456789","lng":"30.123456789","legacy":true}]',
				'highlighted_roads' => '[{"name":"Empty legacy road","coordinates":[]},{"name":"Road","coordinates":[{"lat":"-29.123456789","lng":"30.123456789","legacy":true},{"lat":-29.2,"lng":30.2}]}]',
			)
		);

		self::assertSame(array(array('lat' => -29.123456789, 'lng' => 30.123456789)), $result['boundary']);
		self::assertCount(1, $result['highlights']);
		self::assertSame('Road', $result['highlights'][0]['name']);
		self::assertSame(-29.123456789, $result['highlights'][0]['points'][0]['lat']);
	}

	public function test_territory_geometry_change_detection_preserves_current_card_only_when_unchanged(): void {
		$geometry = array(
			'coordinates' => $this->metadata()['boundarySections'][0],
			'highlightedRoads' => array(
				array('name' => 'Manual trace 1', 'coordinates' => $this->metadata()['highlights'][0]['points']),
			),
		);
		$current = array(
			'id' => 'territory-7',
			'group_id' => 7,
			'geometry_encrypted' => Security::encrypt_json($geometry, 'territory.geometry', 'territory-7', 7),
		);
		$input = array(
			'coordinates' => $geometry['coordinates'],
			'highlightedRoads' => $geometry['highlightedRoads'],
		);

		self::assertFalse($this->invokeTerritories('geometry_input_changed', $current, $input));
		$input['highlightedRoads'][0]['coordinates'][1]['lng'] = 10.885;
		self::assertTrue($this->invokeTerritories('geometry_input_changed', $current, $input));
	}

	public function test_progress_source_road_ids_and_revision_are_stable_across_highlight_reordering(): void {
		$metadata = $this->metadata();
		$metadata['highlights'][] = array(
			'osmWayId' => '12345',
			'name' => 'Second Road',
			'points' => array(
				array('lat' => -29.83, 'lng' => 10.86),
				array('lat' => -29.82, 'lng' => 10.87),
			),
		);
		$this->storeProgressMetadata($metadata);
		$first = Territory_Map_Cards::progress_source('territory-7');
		self::assertIsArray($first);

		$metadata['highlights'] = array_reverse($metadata['highlights']);
		$this->storeProgressMetadata($metadata);
		$second = Territory_Map_Cards::progress_source('territory-7');
		self::assertIsArray($second);

		$firstIds = array_column($first['roads'], 'id', 'name');
		$secondIds = array_column($second['roads'], 'id', 'name');
		ksort($firstIds);
		ksort($secondIds);
		self::assertSame($firstIds, $secondIds);
		self::assertSame($first['revision'], $second['revision']);
	}

	public function test_progress_source_same_name_blocks_keep_geometry_ids_across_reordering(): void {
		$metadata               = $this->metadata();
		$metadata['highlights'] = array(
			array(
				'osmWayId' => '301',
				'name'     => 'Brackett Road',
				'points'   => array(
					array('lat' => -29.85, 'lng' => 10.801),
					array('lat' => -29.85, 'lng' => 10.81),
				),
			),
			array(
				'osmWayId' => '301',
				'name'     => 'Brackett Road',
				'points'   => array(
					array('lat' => -29.85, 'lng' => 10.81),
					array('lat' => -29.849, 'lng' => 10.815),
					array('lat' => -29.85, 'lng' => 10.819),
				),
			),
		);
		$this->storeProgressMetadata($metadata);
		$first = Territory_Map_Cards::progress_source('territory-7');
		self::assertIsArray($first);

		$metadata['highlights'] = array_reverse($metadata['highlights']);
		$this->storeProgressMetadata($metadata);
		$second = Territory_Map_Cards::progress_source('territory-7');
		self::assertIsArray($second);

		$ids_by_geometry = static function (array $roads): array {
			$result = array();
			foreach ($roads as $road) {
				$key            = (string) wp_json_encode($road['points'], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
				$result[$key] = $road['id'];
			}
			ksort($result);
			return $result;
		};
		self::assertSame($ids_by_geometry($first['roads']), $ids_by_geometry($second['roads']));
		self::assertSame($first['revision'], $second['revision']);
	}

	public function test_progress_source_assigns_distinct_ids_to_exact_duplicate_roads(): void {
		$metadata = $this->metadata();
		$metadata['highlights'][] = $metadata['highlights'][0];
		$this->storeProgressMetadata($metadata);

		$source = Territory_Map_Cards::progress_source('territory-7');
		self::assertIsArray($source);
		self::assertCount(2, $source['roads']);
		self::assertNotSame($source['roads'][0]['id'], $source['roads'][1]['id']);
		self::assertCount(2, array_unique(array_column($source['roads'], 'id')));
	}

	public function test_locked_allocation_sync_source_is_browserless_but_requires_a_transaction(): void {
		$this->storeProgressMetadata($this->metadata());
		$expected = Territory_Map_Cards::progress_source('territory-7');
		$GLOBALS['clm_test_session_token'] = '';

		try {
			Territory_Map_Cards::progress_source('territory-7');
			self::fail('The public progress source was revealed without a browser session.');
		} catch (Sensitive_Domain_Error) {
			self::assertCount(1, $this->db->audit_rows);
		}

		try {
			Territory_Map_Cards::progress_source_for_locked_allocation_sync('territory-7');
			self::fail('The internal progress source was revealed without a transaction.');
		} catch (LogicException $error) {
			self::assertStringContainsString('transaction could not be verified', $error->getMessage());
			self::assertCount(1, $this->db->audit_rows);
		}

		$this->db->external_transaction_open = true;
		$actual = Territory_Map_Cards::progress_source_for_locked_allocation_sync('territory-7');

		self::assertSame($expected, $actual);
		self::assertCount(3, $this->db->transaction_queries);
		self::assertMatchesRegularExpression('/^SAVEPOINT clm_external_tx_[a-f0-9]{16}$/', $this->db->transaction_queries[0]);
		self::assertMatchesRegularExpression('/^SAVEPOINT clm_external_tx_[a-f0-9]{16}$/', $this->db->transaction_queries[1]);
		self::assertSame('RELEASE ' . $this->db->transaction_queries[1], $this->db->transaction_queries[2]);
		self::assertCount(2, $this->db->audit_rows);
		self::assertSame('territory.map_card.progress_source.reveal', $this->db->audit_rows[1]['action_name']);
		$metadata = json_decode((string) $this->db->audit_rows[1]['metadata'], true, 8, JSON_THROW_ON_ERROR);
		self::assertSame(array('available' => true, 'road_count' => 1), $metadata);
	}

	public function test_locked_allocation_sync_source_audits_a_missing_card(): void {
		$GLOBALS['clm_test_session_token'] = '';

		$source = Db::transaction(
			static fn (): ?array => Territory_Map_Cards::progress_source_for_locked_allocation_sync('territory-7')
		);

		self::assertNull($source);
		self::assertCount(1, $this->db->audit_rows);
		self::assertSame('territory.map_card.progress_source.reveal', $this->db->audit_rows[0]['action_name']);
		$metadata = json_decode((string) $this->db->audit_rows[0]['metadata'], true, 8, JSON_THROW_ON_ERROR);
		self::assertSame(array('available' => false, 'road_count' => 0), $metadata);
	}

	public function test_locked_allocation_sync_source_retains_group_scope_authorization(): void {
		$this->db->territory['group_id'] = 8;
		$GLOBALS['clm_test_session_token'] = '';

		try {
			Db::transaction(
				static fn (): ?array => Territory_Map_Cards::progress_source_for_locked_allocation_sync('territory-7')
			);
			self::fail('A browserless allocation sync crossed its authorized group scope.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
			self::assertSame('group_forbidden', $error->error_code());
		}
		self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $this->db->transaction_queries);
		self::assertSame(array(), $this->db->audit_rows);
	}

	public function test_territory_domain_hooks_rewrap_delete_and_assigned_reveal(): void {
		$territories = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Territories.php');
		self::assertStringContainsString('Territory_Map_Cards::rewrap_for_group_move( $id, $old_group, $group_id )', $territories);
		self::assertStringContainsString("Territory_Map_Cards::delete_for_territory( \$id, \$old_group, 'territory.map_card.invalidate_geometry' )", $territories);
		self::assertStringContainsString("Territory_Map_Cards::delete_for_territory( \$id, \$group_id, 'territory.map_card.delete_cascade' )", $territories);
		self::assertStringContainsString("\$card['mapCard'] = Territory_Map_Cards::assigned_card_image", $territories);
	}

	/** @return array<string,mixed> */
	private function metadata(): array {
		return array(
			'version' => 4,
			'view' => array(
				'center' => array('lat' => -29.8492, 'lng' => 10.8791),
				'zoom' => 14,
				'rotation' => 35,
			),
			'boundarySections' => array(
				array(
					array('lat' => -29.85, 'lng' => 10.87),
					array('lat' => -29.84, 'lng' => 10.88),
					array('lat' => -29.86, 'lng' => 10.89),
				),
			),
			'highlights' => array(
				array(
					'osmWayId' => null,
					'name' => 'Manual trace 1',
					'points' => array(
						array('lat' => -29.85, 'lng' => 10.87),
						array('lat' => -29.84, 'lng' => 10.88),
					),
				),
			),
			'roadStyle' => array(
				'color' => '#15803d',
				'opacity' => 0.35,
			),
			'attribution' => '© OpenStreetMap contributors',
		);
	}

	/** @return array<string,mixed> */
	private function multipartMetadata(): array {
		$metadata = $this->metadata();
		$metadata['boundarySections'][] = array(
			array('lat' => -29.82, 'lng' => 10.91),
			array('lat' => -29.81, 'lng' => 10.92),
			array('lat' => -29.83, 'lng' => 10.93),
		);
		return $metadata;
	}

	/** @param array<string,mixed> $overrides @return array<string,mixed> */
	private function mobileRow(array $overrides = array()): array {
		return array_merge(
			array(
				'territory_id' => 'territory-mobile',
				'static_group_id' => null,
				'number' => 1,
				'locality' => 'Mobile locality',
				'territory_type' => 'house_to_house',
				'status' => 'active',
				'is_exception' => 0,
				'allocation_type' => 'unassigned',
				'allocation_group_id' => null,
				'allocation_purpose' => 'field_service',
				'allocation_assigned_date' => null,
				'allocation_estimated_completion_date' => null,
				'allocation_group_label' => null,
				'card_group_id' => null,
				'rendered_image_encrypted' => null,
				'card_payload_encrypted' => null,
				'renderer_provenance' => null,
				'byte_size' => null,
				'width' => null,
				'height' => null,
				'key_id' => null,
				'card_captured_at' => null,
			),
			$overrides
		);
	}

	/**
	 * @param array<string,mixed> $metadata Editor metadata fixture.
	 * @return array<string,mixed>
	 */
	private function mobileStoredRow(string $territoryId, ?int $groupId, string $image, array $metadata): array {
		$stored = $this->invoke(
			'storage_values',
			$territoryId,
			$groupId,
			$image,
			$metadata,
			'2030-01-02 03:04:05',
			990701
		);
		return $this->mobileRow(
			array_merge(
				$stored,
				array(
					'territory_id' => $territoryId,
					'static_group_id' => $groupId,
					'card_group_id' => $groupId,
					'card_captured_at' => '2030-01-02 03:04:05',
				)
			)
		);
	}

	/** @return array<string,mixed> */
	private function legacyMetadata(int $version): array {
		$canonical = $this->metadata();
		if (3 === $version) {
			$canonical['version'] = 3;
			unset($canonical['view']['rotation']);
			return $canonical;
		}
		$legacy = array(
			'version' => $version,
			'view' => $canonical['view'],
			'boundary' => $canonical['boundarySections'][0],
			'highlights' => $canonical['highlights'],
		);
		unset($legacy['view']['rotation']);
		if (2 === $version) {
			$legacy['roadStyle'] = $canonical['roadStyle'];
		}
		$legacy['attribution'] = $canonical['attribution'];
		return $legacy;
	}

	/** @return list<list<array{lat:float,lng:float}>> */
	private function boundarySections(int $section_count, int $point_count): array {
		self::assertGreaterThanOrEqual($section_count * 3, $point_count);
		$sections = array();
		$remaining = $point_count;
		for ($section_index = 0; $section_index < $section_count; ++$section_index) {
			$points_in_section = intdiv($remaining, $section_count - $section_index);
			$remaining -= $points_in_section;
			$center_lat = -40.0 + ($section_index * 0.1);
			$center_lng = 30.0;
			$section = array();
			for ($point_index = 0; $point_index < $points_in_section; ++$point_index) {
				$angle = 2.0 * M_PI * $point_index / $points_in_section;
				$section[] = array(
					'lat' => round($center_lat + (0.01 * sin($angle)), 8),
					'lng' => round($center_lng + (0.01 * cos($angle)), 8),
				);
			}
			$sections[] = $section;
		}
		self::assertSame(0, $remaining);
		return $sections;
	}

	/** @return array<string,mixed> */
	private function largeLegacyMetadataAtSizeCap(int $version): array {
		$legacy = $this->legacyMetadata($version);
		$legacy['highlights'] = array();
		$remaining_points = 9_997;
		for ($highlight_index = 0; $highlight_index < 500; ++$highlight_index) {
			$point_count = intdiv($remaining_points, 500 - $highlight_index);
			$remaining_points -= $point_count;
			$points = array();
			for ($point_index = 0; $point_index < $point_count; ++$point_index) {
				$points[] = array(
					'lat' => round(-29.9 + ($point_index * 0.00000001), 8),
					'lng' => round(10.8 + ($point_index * 0.00000001), 8),
				);
			}
			$legacy['highlights'][] = array(
				'osmWayId' => null,
				'name' => 'x',
				'points' => $points,
			);
		}
		self::assertSame(0, $remaining_points);

		$json = wp_json_encode($legacy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
		self::assertIsString($json);
		$padding = 512_000 - strlen($json);
		self::assertGreaterThan(0, $padding);
		foreach ($legacy['highlights'] as &$highlight) {
			$extra = min(299, $padding);
			$highlight['name'] .= str_repeat('x', $extra);
			$padding -= $extra;
			if (0 === $padding) {
				break;
			}
		}
		unset($highlight);
		self::assertSame(0, $padding, 'The valid metadata fields must have enough capacity to reach the byte cap.');
		return $legacy;
	}

	private function jpeg(int $width, int $height): string {
		if (! function_exists('imagecreatetruecolor') || ! function_exists('imagejpeg')) {
			self::markTestSkipped('GD is required to build an in-memory JPEG fixture.');
		}
		$image = imagecreatetruecolor($width, $height);
		self::assertNotFalse($image);
		$color = imagecolorallocate($image, 238, 238, 238);
		imagefill($image, 0, 0, $color);
		ob_start();
		imagejpeg($image, null, 10);
		$bytes = ob_get_clean();
		imagedestroy($image);
		self::assertIsString($bytes);
		return $bytes;
	}

	/** @param array<string,mixed> $metadata */
	private function assertMetadataRejected(array $metadata): void {
		try {
			$this->invoke('editor_metadata', $metadata);
			self::fail('Invalid editor metadata was accepted.');
		} catch (Domain_Error) {
			self::assertTrue(true);
		}
	}

	/** @param array<string,mixed> $metadata */
	private function assertMetadataTooLarge(array $metadata): void {
		try {
			$this->invoke('editor_metadata', $metadata);
			self::fail('Oversized editor metadata was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame(413, $error->status());
			self::assertSame('too_large', $error->error_code());
		}
	}

	/** @param array<string,mixed> $metadata */
	private function assertStoredMetadataRejected(array $metadata): void {
		try {
			$this->decryptMetadata($metadata);
			self::fail('Invalid stored editor metadata was accepted.');
		} catch (Domain_Error) {
			self::assertTrue(true);
		}
	}

	/**
	 * @param array<string,mixed> $metadata Editor metadata to encrypt.
	 * @return array<string,mixed>
	 */
	private function decryptMetadata(array $metadata): array {
		return $this->invoke(
			'decrypt_metadata',
			array(
				'territory_id' => 'territory-7',
				'card_payload_encrypted' => Security::encrypt_json($metadata, 'territory.map_card.payload', 'territory-7', 7),
			),
			7
		);
	}

	/** @param array<string,mixed> $metadata */
	private function storeProgressMetadata(array $metadata): void {
		$this->db->card = array(
			'territory_id' => 'territory-7',
			'group_id' => 7,
			'card_payload_encrypted' => Security::encrypt_json(
				$metadata,
				'territory.map_card.payload',
				'territory-7',
				7
			),
		);
	}

	private function invoke(string $method, mixed ...$args): mixed {
		return (new ReflectionMethod(Territory_Map_Cards::class, $method))->invoke(null, ...$args);
	}

	private function invokeTerritories(string $method, mixed ...$args): mixed {
		return (new ReflectionMethod(Territories::class, $method))->invoke(null, ...$args);
	}
}
