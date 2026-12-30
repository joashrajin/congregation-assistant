<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Security;
use PHPUnit\Framework\TestCase;

/** Capture territory overview queries without materializing assignment history. */
final class TerritoryOverviewWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $queries = array();
	/** @var list<array<string,mixed>> */
	public array $aggregateRows = array();
	/** @var list<array<string,mixed>> */
	public array $latestRows = array();
	/** @var list<array<string,mixed>> */
	public array $recentRows = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$token = 'territory_query_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $token, string $output): array {
		unset($output);
		$prepared = $this->prepared[$token];
		$this->queries[] = $prepared;
		if (str_contains($prepared['query'], 'total_times_worked')) {
			return $this->aggregateRows;
		}
		if (str_contains($prepared['query'], 'ORDER BY latest.territory_id DESC, latest.date_assigned DESC, latest.id DESC LIMIT 1')) {
			return $this->latestRows;
		}
		if (str_contains($prepared['query'], 'a.date_completed IS NOT NULL')) {
			return $this->recentRows;
		}
		return array();
	}
}

/** Provide distinct authoritative user and active-group sets for allocation authorization. */
final class TerritoryAllocationAccessWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<int> */
	public array $userGroupIds = array(1);
	/** @var list<int> */
	public array $activeGroupIds = array(1, 2);
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$token = 'territory_allocation_access_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<int> */
	public function get_col(string $token): array {
		$query = $this->prepared[$token]['query'] ?? '';
		return str_contains($query, 'SELECT og.group_id') ? $this->userGroupIds : $this->activeGroupIds;
	}
}

/** Exercise a no-op allocation write when static and responsibility scopes differ. */
final class TerritoryNoOpAllocationUpdateWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,mixed> */
	public array $territory = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $getVarQueries = array();
	/** @var array<string,mixed> */
	public array $updatedData = array();
	/** @var array<string,mixed> */
	public array $cycleUpdatedData = array();
	public ?string $cycleAssignedDate = null;
	public ?string $cycleEstimatedDate = null;
	public bool $hasCurrentCycle = true;
	/** @var array<string,mixed>|null */
	public ?array $lockedTerritory = null;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$token = 'territory_no_op_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<int> */
	public function get_col(string $token): array {
		$query = $this->prepared[$token]['query'] ?? '';
		return str_contains($query, 'SELECT og.group_id') ? array(1) : array(1, 2);
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $token, string $output): ?array {
		unset($output);
		$query = $this->prepared[$token]['query'] ?? '';
		$table = (string) ($this->prepared[$token]['args'][0] ?? '');
		if (str_contains($table, 'territory_allocation_cycles')) {
			if (!$this->hasCurrentCycle) {
				return null;
			}
			return array(
				'id' => 'cycle-1',
				'territory_id' => 'territory-1',
				'group_id' => $this->territory['allocation_group_id'] ?? null,
				'allocation_type' => $this->territory['allocation_type'] ?? 'service_group',
				'allocation_purpose' => $this->territory['allocation_purpose'] ?? 'field_service',
				'assigned_date' => $this->cycleAssignedDate,
				'estimated_completion_date' => $this->cycleEstimatedDate,
				'status' => 'in_progress',
				'date_completed' => null,
				'current_slot' => 1,
				'row_version' => 1,
			);
		}
		if (null !== $this->lockedTerritory && str_contains($query, 'FOR UPDATE')) {
			return $this->lockedTerritory;
		}
		return $this->territory;
	}

	public function get_var(string $token): mixed {
		$prepared = $this->prepared[$token] ?? array('query' => '', 'args' => array());
		$this->getVarQueries[] = $prepared;
		return $prepared['args'][1] ?? null;
	}

	public function query(string $query): int {
		unset($query);
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where): int {
		unset($where);
		if (str_contains($table, 'territory_allocation_cycles')) {
			$this->cycleUpdatedData = $data;
			$this->cycleAssignedDate = $data['assigned_date'] ?? null;
			$this->cycleEstimatedDate = $data['estimated_completion_date'] ?? null;
			return 1;
		}
		$this->updatedData = $data;
		$this->territory = array_replace($this->territory, $data);
		return 1;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int {
		unset($table, $data, $formats);
		return 1;
	}
}

/** Exercise territory assignment mutations through their transactional candidate checks. */
final class TerritoryAssignmentMutationWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public int $insert_id = 1;
	public bool $wrote = false;
	public ?string $dateCompleted = null;
	public bool $scopeAvailable = true;
	public bool $groupActive = true;
	public bool $groupLabelReadError = false;
	public ?string $groupLabel = 'Group Seven';
	public string $assigneeType = 'overseer';
	public ?int $overseerUserId = 800;
	public string $overseerName = 'Existing Overseer';
	public string $allocationType = 'service_group';
	public ?int $allocationGroupId = 7;
	public string $allocationPurpose = 'field_service';
	public string $assignmentAllocationPurpose = 'field_service';
	/** @var array<string,mixed> */
	public array $insertedData = array();
	/** @var array<string,mixed> */
	public array $updatedData = array();
	/** @var list<string> */
	public array $transactionQueries = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$token = 'territory_mutation_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<int> */
	public function get_col(string $token): array {
		unset($token);
		return array(7);
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $token, string $output): ?array {
		unset($output);
		$prepared = $this->prepared[$token];
		$table = (string) ($prepared['args'][0] ?? '');
		if (str_contains($table, 'territory_assignments')) {
			return array(
				'id' => 'assignment-1',
				'territory_id' => 'territory-1',
				'group_id' => 7,
				'allocation_purpose' => $this->assignmentAllocationPurpose,
				'assignee_type' => $this->assigneeType,
				'overseer_user_id' => $this->overseerUserId,
				'overseer_name' => $this->overseerName,
				'service_year' => '2030',
				'date_assigned' => '2030-01-01',
				'date_completed' => $this->dateCompleted,
				'territory_number' => '1',
				'territory_locality' => 'Test locality',
				'territory_type' => 'house_to_house',
				'created_at' => '2030-01-01 00:00:00',
				'updated_at' => '2030-01-01 00:00:00',
			);
		}
		if (str_contains($table, 'territories')) {
			return array(
				'id' => 'territory-1',
				'group_id' => 7,
				'allocation_type' => $this->allocationType,
				'allocation_group_id' => $this->allocationGroupId,
				'allocation_purpose' => $this->allocationPurpose,
				'status' => 'active',
				'is_exception' => 0,
			);
		}
		return null;
	}

	public function get_var(string $token): mixed {
		$prepared = $this->prepared[$token] ?? array('query' => '', 'args' => array());
		if (str_contains($prepared['query'], 'revoked_at IS NULL')) {
			return $this->scopeAvailable ? ($prepared['args'][1] ?? null) : null;
		}
		if (
			str_contains((string) ($prepared['args'][0] ?? ''), 'groups')
			&& str_contains($prepared['query'], 'SELECT id FROM')
			&& str_contains($prepared['query'], 'FOR UPDATE')
		) {
			return $this->groupActive ? ($prepared['args'][1] ?? null) : null;
		}
		if (str_contains($prepared['query'], 'SELECT label FROM')) {
			if ($this->groupLabelReadError) {
				$this->last_error = 'forced group label read failure';
			}
			return $this->groupLabel;
		}
		return null;
	}

	public function query(string $query): int {
		$this->transactionQueries[] = $query;
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data): int {
		if (str_contains($table, 'territory_assignments')) {
			$this->insertedData = $data;
		}
		$this->wrote = true;
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where): int {
		unset($where);
		if (str_contains($table, 'territory_assignments')) {
			$this->updatedData = $data;
		}
		$this->wrote = true;
		return 1;
	}
}

/** Capture the narrow assigned-card query for a Group Overseer. */
final class AssignedTerritoryCardsWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $resultQueries = array();
	/** @var list<array<string,mixed>> */
	public array $assignedRows = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$token = 'assigned_territory_query_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<int> */
	public function get_col(string $token): array {
		unset($token);
		return array(7);
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $token, string $output): array {
		unset($output);
		$prepared = $this->prepared[$token];
		$this->resultQueries[] = $prepared;
		return $this->assignedRows;
	}
}

/** Stateful double for mobile territory request and completion flows. */
final class MobileTerritoryRequestWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public int $insert_id = 7;
	/** @var array<string,mixed>|null */
	public ?array $territoryRow = null;
	public ?string $openAssignmentId = null;
	public ?string $openRequestId = null;
	/** @var array<string,mixed>|null */
	public ?array $completeRow = null;
	/** @var array<string,mixed>|null */
	public ?array $completedRow = null;
	/** @var array<string,mixed>|null */
	public ?array $requestRow = null;
	/** @var array<string,mixed>|null Full request row for approve/decline reads. */
	public ?array $requestRowFull = null;
	/** @var list<array<string,mixed>> */
	public array $inserts = array();
	/** @var list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	/** @var list<array<string,mixed>> */
	public array $requestCardRows = array();
	/** @var array{query:string,args:list<mixed>}|null */
	public ?array $requestCardQuery = null;
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$args ): string {
		$token = 'mobile_territory_request_' . count( $this->prepared );
		$this->prepared[ $token ] = array( 'query' => $query, 'args' => $args );
		return $token;
	}

	/** @return list<int> */
	public function get_col( string $token ): array {
		unset( $token );
		return array( 7 );
	}

	/** @return array<string,mixed>|null */
	public function get_row( string $token, string $output ): ?array {
		unset( $output );
		$prepared = $this->prepared[ $token ];
		$query    = $prepared['query'];
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'territory_requests' ) && str_contains( $query, 'SELECT * FROM %i WHERE id = %s' ) ) {
			return $this->requestRowFull;
		}
		if ( str_contains( $query, 'SELECT * FROM %i WHERE id = %s' ) ) {
			return $this->territoryRow;
		}
		if ( str_contains( $query, 'SELECT r.*, t.number' ) ) {
			return $this->requestRow;
		}
		if ( str_contains( $query, 'INNER JOIN %i t ON t.id = a.territory_id WHERE a.id = %s' ) ) {
			return $this->completedRow;
		}
		if ( str_contains( $query, 'a.date_completed IS NULL' ) ) {
			return $this->completeRow;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results( string $token, string $output ): array {
		unset( $output );
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		if ( str_contains( $prepared['query'], "t.allocation_type = 'service_group'" ) ) {
			$this->requestCardQuery = $prepared;
			return $this->requestCardRows;
		}
		return array();
	}

	public function get_var( string $token ): mixed {
		$prepared = $this->prepared[ $token ] ?? array( 'query' => '', 'args' => array() );
		$query    = $prepared['query'];
		$table    = (string) ( $prepared['args'][0] ?? '' );
		if ( str_contains( $table, 'territory_requests' ) && str_contains( $query, 'FOR UPDATE' ) ) {
			return $this->openRequestId;
		}
		if ( str_contains( $table, 'territory_assignments' ) && str_contains( $query, 'date_completed IS NULL' ) ) {
			return $this->openAssignmentId;
		}
		return null;
	}

	public function query( string $query ): int {
		unset( $query );
		return 1;
	}

	/** @param array<string,mixed> $data */
	public function insert( string $table, array $data ): int {
		$this->inserts[] = array( 'table' => $table, 'data' => $data );
		return 1;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		$this->updates[] = array( 'table' => $table, 'data' => $data, 'where' => $where );
		return 1;
	}
}

/** Exercise the locking uniqueness guard for nullable territory ownership. */
final class UnassignedTerritoryNumberWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public ?string $anchorId = '2';
	public ?string $duplicateId = null;
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$this->prepared[] = array('query' => $query, 'args' => $args);
		return 'unassigned_number_' . (count($this->prepared) - 1);
	}

	public function get_var(string $token): ?string {
		$index = (int) str_replace('unassigned_number_', '', $token);
		$query = $this->prepared[$index]['query'] ?? '';
		return str_contains($query, 'ORDER BY id LIMIT 1') && ! str_contains($query, 'group_id IS NULL') ? $this->anchorId : $this->duplicateId;
	}

	public function query(string $query): int {
		unset($query);
		return 1;
	}
}

final class TerritoriesTest extends TestCase {
	private string $originalTimezone;
	private string $originalNow;
	/** @var list<array{0:mixed,1:array<int,WP_User>,2:int}> */
	private array $mobileOverseerTeardown = array();

	protected function setUp(): void {
		$this->originalTimezone = (string) $GLOBALS['clm_test_timezone'];
		$this->originalNow = (string) $GLOBALS['clm_test_now'];
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	protected function tearDown(): void {
		foreach ( array_reverse( $this->mobileOverseerTeardown ) as [$wpdb, $users, $userId] ) {
			$GLOBALS['wpdb'] = $wpdb;
			$GLOBALS['clm_test_users'] = $users;
			$GLOBALS['clm_test_current_user_id'] = $userId;
		}
		$this->mobileOverseerTeardown = array();
		$GLOBALS['clm_test_timezone'] = $this->originalTimezone;
		$GLOBALS['clm_test_now'] = $this->originalNow;
		$GLOBALS['clm_test_congregation_profile'] = array();
	}

	public function test_boundary_operations_require_congregation_wide_management_scope(): void {
		foreach (array('update_boundary', 'boundary', 'delete_boundary') as $name) {
			$method = new ReflectionMethod(Territories::class, $name);
			$lines = file($method->getFileName());
			self::assertIsArray($lines);
			$source = implode(
				'',
				array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)
			);

			self::assertStringContainsString('Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES )', $source, $name);
		}
	}

	public function test_territory_and_boundary_polygons_must_be_drawable_simple_areas(): void {
		$valid = array(
			array('lat' => -26.1, 'lng' => 28.1),
			array('lat' => -26.1, 'lng' => 28.2),
			array('lat' => -26.2, 'lng' => 28.2),
		);
		$closed = array_merge($valid, array($valid[0]));

		self::assertSame($valid, json_decode($this->invoke('polygon', $valid, 'coordinates'), true));
		self::assertSame($closed, json_decode($this->invoke('polygon', $closed, 'coordinates'), true));

		$invalid = array(
			'requires at least 3 unique points' => array($valid[0], $valid[1], $valid[0]),
			'must enclose a non-zero area' => array(
				array('lat' => 0, 'lng' => 0),
				array('lat' => 1, 'lng' => 1),
				array('lat' => 2, 'lng' => 2),
			),
			'must not self-intersect' => array(
				array('lat' => 0, 'lng' => 0),
				array('lat' => 1, 'lng' => 1),
				array('lat' => 0, 'lng' => 1),
				array('lat' => 1, 'lng' => 0),
			),
			'must not repeat polygon vertices' => array(
				array('lat' => 0, 'lng' => 0),
				array('lat' => 0, 'lng' => 2),
				array('lat' => 1, 'lng' => 1),
				array('lat' => 0, 'lng' => 2),
				array('lat' => 2, 'lng' => 0),
			),
		);

		foreach ($invalid as $message => $points) {
			try {
				$this->invoke('polygon', $points, 'coordinates');
				self::fail('Expected invalid polygon coordinates to be rejected.');
			} catch (Domain_Error $error) {
				self::assertStringContainsString($message, $error->getMessage());
			}
		}
	}

	public function test_highlighted_roads_require_two_distinct_points(): void {
		$point = array('lat' => -26.1, 'lng' => 28.1);
		$other = array('lat' => -26.2, 'lng' => 28.2);

		foreach (array(array($point), array($point, $point)) as $coordinates) {
			try {
				$this->invoke(
					'roads',
					array(array('name' => 'Road', 'coordinates' => $coordinates))
				);
				self::fail('Expected an undrawable road to be rejected.');
			} catch (Domain_Error $error) {
				self::assertStringContainsString('at least 2', $error->getMessage());
			}
		}

		$roads = json_decode(
			$this->invoke(
				'roads',
				array(array('name' => 'Road', 'coordinates' => array($point, $other)))
			),
			true
		);
		self::assertSame(array($point, $other), $roads[0]['coordinates']);
	}

	public function test_changed_polygons_have_a_cpu_safety_cap_without_blocking_unchanged_legacy_geometry(): void {
		$points = array();
		for ($index = 0; $index < 1001; ++$index) {
			$points[] = array('lat' => $index / 1000, 'lng' => $index / 2000);
		}

		try {
			$this->invoke('polygon', $points, 'coordinates');
			self::fail('Expected an oversized changed polygon to be rejected before quadratic validation.');
		} catch (Domain_Error $error) {
			self::assertSame(413, $error->status());
			self::assertSame('too_large', $error->error_code());
			self::assertStringContainsString('at most 1,000 points', $error->getMessage());
		}

		$preserved = json_decode($this->invoke('polygon', $points, 'coordinates', $points), true);
		self::assertCount(1001, $preserved);

		$changed = $points;
		$changed[500]['lng'] += 0.0001;
		try {
			$this->invoke('polygon', $changed, 'coordinates', $points);
			self::fail('Expected a changed oversized legacy polygon to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame('too_large', $error->error_code());
		}
	}

	public function test_partial_territory_update_atomically_migrates_all_legacy_private_data(): void {
		$id = 'territory-1';
		$current = array(
			'id' => $id,
			'group_id' => 7,
			'coordinates' => '[{"lat":-26.1,"lng":28.1},{"lat":-26.1,"lng":28.2},{"lat":-26.2,"lng":28.2}]',
			'highlighted_roads' => '[{"name":"Road","coordinates":[{"lat":-26.1,"lng":28.1},{"lat":-26.2,"lng":28.2}]}]',
			'geometry_encrypted' => '',
			'notes' => 'Private legacy note',
			'exception_reason' => 'Private legacy reason',
			'private_payload_encrypted' => '',
		);

		$data = $this->invoke('values', array('locality' => 'Updated'), false, $id, 7, $current);

		self::assertNull($data['coordinates']);
		self::assertNull($data['highlighted_roads']);
		self::assertNull($data['notes']);
		self::assertNull($data['exception_reason']);
		$geometry = Security::decrypt_json($data['geometry_encrypted'], 'territory.geometry', $id, 7);
		$private = Security::decrypt_json($data['private_payload_encrypted'], 'territory.private', $id, 7);
		self::assertCount(3, $geometry['coordinates']);
		self::assertSame('Road', $geometry['highlightedRoads'][0]['name']);
		self::assertSame('Private legacy note', $private['notes']);
		self::assertSame('Private legacy reason', $private['exceptionReason']);
	}

	public function test_unassigned_territory_projection_and_encryption_preserve_null_scope(): void {
		$id = 'territory-unassigned';
		$current = array(
			'id' => $id,
			'group_id' => null,
			'number' => 12,
			'locality' => 'Universal pool',
			'territory_type' => 'house_to_house',
			'status' => 'active',
			'is_exception' => 0,
			'boundaries_drawn' => 0,
			'geometry_encrypted' => Security::encrypt_json(
				array('coordinates' => array(), 'highlightedRoads' => array()),
				'territory.geometry',
				$id,
				null
			),
			'private_payload_encrypted' => Security::encrypt_json(
				array('notes' => 'Unassigned note', 'exceptionReason' => ''),
				'territory.private',
				$id,
				null
			),
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-01 00:00:00',
		);

		self::assertNull($this->invoke('input_group_id', null));
		self::assertSame(7, $this->invoke('input_group_id', 7));
		self::assertNull($this->invoke('shape', $current)['groupId']);
		self::assertNull($this->invoke('shape_summary', $current)['groupId']);
		self::assertSame('Unassigned note', $this->invoke('private_from_row', $current)['notes']);

		$assigned = $current;
		$assigned['group_id'] = 7;
		$assigned['geometry_encrypted'] = Security::encrypt_json(
			array('coordinates' => array(), 'highlightedRoads' => array()),
			'territory.geometry',
			$id,
			7
		);
		$assigned['private_payload_encrypted'] = Security::encrypt_json(
			array('notes' => 'Move safely', 'exceptionReason' => ''),
			'territory.private',
			$id,
			7
		);
		$values = $this->invoke('values', array('locality' => 'Universal pool'), false, $id, null, $assigned);
		self::assertSame('Move safely', Security::decrypt_json($values['private_payload_encrypted'], 'territory.private', $id, null)['notes']);
		self::assertSame(array(), Security::decrypt_json($values['geometry_encrypted'], 'territory.geometry', $id, null)['coordinates']);

		try {
			$this->invoke('input_group_id', 0);
			self::fail('Expected group zero to remain invalid rather than becoming unassigned.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('groupId', $error->getMessage());
		}
	}

	public function test_nullable_group_contract_uses_global_scope_and_explicit_null_updates(): void {
		$list = $this->methodSource('list');
		self::assertStringContainsString("Security::can_all_active_groups( 'clm_manage_territories' )", $list);
		self::assertStringContainsString('group_id IS NULL', $list);

		$create = $this->methodSource('create');
		self::assertStringContainsString("Security::require_scope( \$group_id, 'clm_manage_territories' )", $create);
		self::assertStringContainsString("Security::require_audit( 'territory.create', 'territory', \$id, \$group_id )", $create);

		$update = $this->methodSource('update');
		self::assertStringContainsString("array_key_exists( 'groupId', \$input )", $update);
		self::assertStringContainsString('self::allocation_request', $update);
		self::assertStringContainsString("'territory_group_changed'", $update);
		self::assertStringContainsString('if ( $locked_group !== $expected_group )', $update);
		self::assertLessThan(strpos($update, 'SELECT * FROM %i WHERE id = %s FOR UPDATE'), strpos($update, 'self::lock_unassigned_number_namespace()'));
		self::assertStringContainsString('Territory_Map_Cards::rewrap_for_group_move( $id, $old_group, $group_id )', $update);

		$assignment = $this->methodSource('create_assignment');
		self::assertStringContainsString('self::assignment_group_for_territory( $territory )', $assignment);
		self::assertStringContainsString("'territory_unassigned'", $this->methodSource('assignment_group_for_territory'));

		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString("null === \$territory['groupId'] ? null : (int) \$territory['groupId']", $routes);
		self::assertStringContainsString("'territory.reveal', 'territory', (string) \$territory['id'], \$group_id", $routes);
		self::assertStringContainsString("'allocationAssignedDate', 'allocationEstimatedCompletionDate', 'expectedAllocationRevision'", $routes);
	}

	public function test_allocation_targets_use_real_groups_and_congregation_scope_for_special_pools(): void {
		self::assertSame(
			array('type' => 'unassigned', 'groupId' => null, 'purpose' => 'field_service'),
			$this->invoke('allocation_request', array(), null)
		);
		self::assertSame(
			array('type' => 'unassigned', 'groupId' => null, 'purpose' => 'field_service'),
			$this->invoke('allocation_request', array('groupId' => 5), null)
		);
		self::assertSame(
			array('type' => 'service_group', 'groupId' => 5, 'purpose' => 'field_service'),
			$this->invoke('allocation_request', array('allocationGroupId' => 5), null)
		);
		self::assertSame(
			array('type' => 'midweek_group', 'groupId' => null, 'purpose' => 'field_service'),
			$this->invoke('allocation_request', array('allocationType' => 'midweek_group'), null)
		);
		self::assertSame(
			array('type' => 'circuit_overseer', 'groupId' => null, 'purpose' => 'field_service'),
			$this->invoke('allocation_request', array('allocationType' => 'circuit_overseer'), null)
		);

		foreach (
			array(
				array('allocationType' => 'service_group'),
				array('allocationType' => 'midweek_group', 'allocationGroupId' => 2),
				array('allocationType' => 'not-real'),
				array('allocationPurpose' => 'not-real'),
			) as $invalid
		) {
			try {
				$this->invoke('allocation_request', $invalid, null);
				self::fail('Expected an invalid allocation to be rejected.');
			} catch (Domain_Error) {
				self::addToAssertionCount(1);
			}
		}
	}

	public function test_territory_purpose_is_one_canonical_enum(): void {
		self::assertSame(
			'field_service',
			$this->invoke('allocation_request', array(), null)['purpose']
		);
		self::assertSame(
			'convention_campaign',
			$this->invoke('allocation_request', array('allocationPurpose' => 'convention_campaign'), null)['purpose']
		);
		self::assertSame(
			'memorial_campaign',
			$this->invoke(
				'allocation_request',
				array(),
				array(
					'allocation_type' => 'circuit_overseer',
					'allocation_group_id' => null,
					'allocation_purpose' => 'memorial_campaign',
				)
			)['purpose']
		);
	}

	public function test_current_allocation_dates_are_strict_separate_and_legacy_compatible(): void {
		$assigned = array('type' => 'service_group', 'groupId' => 2, 'purpose' => 'field_service');
		$current = array(
			'allocation_type' => 'service_group',
			'allocation_group_id' => 2,
			'allocation_purpose' => 'field_service',
			'allocation_assigned_date' => null,
			'allocation_estimated_completion_date' => null,
		);

		self::assertSame(
			array('assignedDate' => null, 'estimatedCompletionDate' => null),
			$this->invoke('allocation_schedule_request', array(), $current, $assigned, false)
		);
		self::assertSame(
			array('assignedDate' => '2026-08-04', 'estimatedCompletionDate' => null),
			$this->invoke(
				'allocation_schedule_request',
				array('allocationAssignedDate' => '2026-08-04'),
				$current,
				$assigned,
				false
			)
		);
		self::assertSame(
			array('assignedDate' => '2026-08-04', 'estimatedCompletionDate' => '2026-09-30'),
			$this->invoke(
				'allocation_schedule_request',
				array(
					'allocationAssignedDate' => '2026-08-04',
					'allocationEstimatedCompletionDate' => '2026-09-30',
				),
				$current,
				$assigned,
				true
			)
		);

		foreach (
			array(
				array(array(), $current, $assigned, true, 'allocation_assigned_date_required'),
				array(array('allocationEstimatedCompletionDate' => '2026-09-30'), $current, $assigned, false, 'allocation_assigned_date_required'),
				array(array('allocationAssignedDate' => '2026-02-30'), $current, $assigned, false, 'domain_error'),
				array(
					array('allocationAssignedDate' => '2026-09-30', 'allocationEstimatedCompletionDate' => '2026-09-29'),
					$current,
					$assigned,
					true,
					'domain_error',
				),
				array(
					array('allocationAssignedDate' => '2026-08-04'),
					null,
					array('type' => 'unassigned', 'groupId' => null, 'purpose' => 'field_service'),
					false,
					'unassigned_allocation_dates',
				),
			) as [$input, $row, $allocation, $changed, $code]
		) {
			try {
				$this->invoke('allocation_schedule_request', $input, $row, $allocation, $changed);
				self::fail('Expected invalid current-allocation dates to be rejected.');
			} catch (Domain_Error $error) {
				if ('domain_error' !== $code) self::assertSame($code, $error->error_code());
				else self::addToAssertionCount(1);
			}
		}
	}

	public function test_allocation_date_persistence_clears_on_unassign_and_omits_unrelated_patches(): void {
		$current = array(
			'id' => 'territory-1',
			'group_id' => 1,
			'allocation_type' => 'service_group',
			'allocation_group_id' => 2,
			'allocation_purpose' => 'field_service',
			'allocation_assigned_date' => '2026-08-04',
			'allocation_estimated_completion_date' => '2026-09-30',
			'coordinates' => '[]',
			'highlighted_roads' => '[]',
			'notes' => '',
			'exception_reason' => '',
		);
		$unassigned = array('type' => 'unassigned', 'groupId' => null, 'purpose' => 'field_service');
		$clearedSchedule = $this->invoke(
			'allocation_schedule_request',
			array('allocationType' => 'unassigned'),
			$current,
			$unassigned,
			true
		);
		$data = $this->invoke(
			'values',
			array('allocationType' => 'unassigned', 'allocationGroupId' => null),
			false,
			'territory-1',
			1,
			$current,
			$unassigned,
			$clearedSchedule,
			true
		);
		self::assertNull($data['allocation_assigned_date']);
		self::assertNull($data['allocation_estimated_completion_date']);

		$unrelated = $this->invoke('values', array('locality' => 'Updated'), false, 'territory-1', 1, $current);
		self::assertArrayNotHasKey('allocation_assigned_date', $unrelated);
		self::assertArrayNotHasKey('allocation_estimated_completion_date', $unrelated);
		self::assertTrue($this->invoke('allocation_schedule_fields_supplied', array('allocationAssignedDate' => null)));
		self::assertFalse($this->invoke('allocation_schedule_fields_supplied', array('locality' => 'Updated')));
		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $this->invoke('allocation_revision', $current));
		try {
			$this->invoke('expected_allocation_revision', array());
			self::fail('An allocation-aware PATCH without an observed revision was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('expected_allocation_revision_required', $error->error_code());
		}

		$update = $this->methodSource('update');
		self::assertStringContainsString('hash_equals( $expected_revision, self::allocation_revision( $locked ) )', $update);
		self::assertLessThan(
			strpos($update, 'hash_equals( $expected_revision, self::allocation_revision( $locked ) )'),
			strpos($update, 'SELECT * FROM %i WHERE id = %s FOR UPDATE')
		);
		self::assertStringContainsString('if ( $schedule_supplied && ! $allocation_identity_changed )', $update);
		self::assertStringContainsString('self::assert_no_open_assignment_when_allocation_changes( $locked, $allocation, $allocation_supplied, $id )', $update);
	}

	public function test_territory_shapes_expose_nullable_current_allocation_dates(): void {
		$row = array(
			'id' => 'territory-1',
			'group_id' => null,
			'allocation_type' => 'unassigned',
			'allocation_group_id' => null,
			'allocation_purpose' => 'field_service',
			'number' => 1,
			'locality' => 'Knoll East',
			'territory_type' => 'house_to_house',
			'status' => 'active',
			'is_exception' => 0,
			'boundaries_drawn' => 1,
			'coordinates' => '[]',
			'highlighted_roads' => '[]',
			'notes' => '',
			'exception_reason' => '',
			'created_at' => '2026-08-04 00:00:00',
			'updated_at' => '2026-08-04 00:00:00',
		);
		$unassignedRevision = '';
		foreach (array('shape', 'shape_summary') as $method) {
			$shaped = $this->invoke($method, $row);
			self::assertArrayHasKey('allocationAssignedDate', $shaped);
			self::assertArrayHasKey('allocationEstimatedCompletionDate', $shaped);
			self::assertNull($shaped['allocationAssignedDate']);
			self::assertNull($shaped['allocationEstimatedCompletionDate']);
			self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $shaped['allocationRevision']);
			$unassignedRevision = $shaped['allocationRevision'];
		}

		$row['allocation_type'] = 'circuit_overseer';
		$row['allocation_assigned_date'] = '2026-08-04';
		$row['allocation_estimated_completion_date'] = '2026-09-30';
		$shaped = $this->invoke('shape_summary', $row);
		self::assertSame('2026-08-04', $shaped['allocationAssignedDate']);
		self::assertSame('2026-09-30', $shaped['allocationEstimatedCompletionDate']);
		self::assertNotSame($unassignedRevision, $shaped['allocationRevision']);

		$datedRevision = $shaped['allocationRevision'];
		$row['allocation_estimated_completion_date'] = '2026-10-31';
		$targetRevision = $this->invoke('shape_summary', $row)['allocationRevision'];
		self::assertNotSame(
			$datedRevision,
			$targetRevision,
			'The estimated completion date must change the revision of an otherwise identical allocation.'
		);

		$row['allocation_assigned_date'] = '2026-08-05';
		self::assertNotSame(
			$targetRevision,
			$this->invoke('shape_summary', $row)['allocationRevision'],
			'The assigned date must change the revision of an otherwise identical allocation.'
		);
	}

	public function test_real_allocation_changes_require_current_and_destination_scope_but_no_ops_do_not(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$userId = 970899;
		$db = new TerritoryAllocationAccessWpdb();
		$user = new WP_User(
			$userId,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_users'][$userId] = $user;
		$GLOBALS['clm_test_current_user_id'] = $userId;
		Access::refresh_user_groups($userId);

		$currentGroupTwo = array(
			'allocation_type' => 'service_group',
			'allocation_group_id' => 2,
			'allocation_purpose' => 'field_service',
		);
		$groupOne = array('type' => 'service_group', 'groupId' => 1, 'purpose' => 'field_service');

		try {
			try {
				$this->invoke('require_allocation_change_scope', $currentGroupTwo, $groupOne);
				self::fail('A Group 1-only manager took responsibility from Group 2.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status());
				self::assertSame('group_forbidden', $error->error_code());
			}

			try {
				$this->invoke(
					'require_allocation_change_scope',
					array(
						'allocation_type' => 'unassigned',
						'allocation_group_id' => null,
						'allocation_purpose' => 'field_service',
					),
					$groupOne
				);
				self::fail('A partially scoped manager took responsibility from the congregation pool.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status());
				self::assertSame('congregation_scope_required', $error->error_code());
			}

			$this->invoke(
				'require_allocation_change_scope',
				$currentGroupTwo,
				array('type' => 'service_group', 'groupId' => 2, 'purpose' => 'field_service')
			);
			self::addToAssertionCount(1);

			$update = $this->methodSource('update');
			self::assertStringContainsString('$allocation_changed', $update);
			self::assertStringContainsString('= $allocation_supplied && $expected_allocation !== $requested_allocation', $update);
			self::assertStringContainsString("\$allocation_changed ? \$requested_allocation['groupId'] : null", $update);
			self::assertStringNotContainsString("\$allocation_supplied ? \$requested_allocation['groupId'] : null", $update);
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}
	}

	public function test_no_op_allocation_update_does_not_lock_an_inaccessible_responsibility_group(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$userId = 970898;
		$db = new TerritoryNoOpAllocationUpdateWpdb();
		$db->territory = array(
			'id' => 'territory-1',
			'group_id' => 1,
			'allocation_type' => 'service_group',
			'allocation_group_id' => 2,
			'allocation_purpose' => 'field_service',
			'number' => 1,
			'locality' => 'Static Group 1',
			'territory_type' => 'house_to_house',
			'status' => 'active',
			'is_exception' => 0,
			'boundaries_drawn' => 1,
			'geometry_encrypted' => Security::encrypt_json(
				array('coordinates' => array(), 'highlightedRoads' => array()),
				'territory.geometry',
				'territory-1',
				1
			),
			'private_payload_encrypted' => Security::encrypt_json(
				array('notes' => '', 'exceptionReason' => ''),
				'territory.private',
				'territory-1',
				1
			),
			'coordinates' => null,
			'highlighted_roads' => null,
			'notes' => null,
			'exception_reason' => null,
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-01 00:00:00',
		);
		$user = new WP_User(
			$userId,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);

		try {
			$GLOBALS['wpdb'] = $db;
			$GLOBALS['clm_test_users'][$userId] = $user;
			$GLOBALS['clm_test_current_user_id'] = $userId;
			Access::refresh_user_groups($userId);

			$result = Territories::update(
				'territory-1',
				array(
					'allocationType' => 'service_group',
					'allocationGroupId' => 2,
					'allocationPurpose' => 'field_service',
					'expectedAllocationRevision' => $this->invoke('allocation_revision', $db->territory),
				)
			);

			self::assertSame(2, $result['allocationGroupId']);
			self::assertSame('field_service', $result['allocationPurpose']);
			self::assertSame(array('id' => 'cycle-1', 'rowVersion' => 1), $result['allocationCycleToken']);
			self::assertSame(array(), $db->getVarQueries, 'A canonical no-op must not lock or authorize Group 2.');
			self::assertSame(2, $db->updatedData['allocation_group_id']);

			$visibilityNoOp = Territories::update('territory-1', array('status' => 'active'));
			self::assertSame('active', $visibilityNoOp['status']);
			self::assertSame(array(), $db->getVarQueries, 'An already-trackable no-op must not lock or authorize Group 2.');

			try {
				Territories::update('territory-1', array('status' => 'retired'));
				self::fail('A manager with geometry-only scope retired a territory allocated to another group.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status());
				self::assertSame('group_forbidden', $error->error_code());
			}
			self::assertSame('active', $db->territory['status']);

			$db->territory['status'] = 'retired';
			$db->hasCurrentCycle = false;
			$hiddenNoOp = Territories::update(
				'territory-1',
				array('status' => 'retired', 'locality' => 'Still hidden')
			);
			self::assertSame('retired', $hiddenNoOp['status']);
			self::assertSame('Still hidden', $hiddenNoOp['locality']);
			self::assertNull($hiddenNoOp['allocationCycleToken']);
			self::assertSame(array(), $db->getVarQueries, 'An already-untrackable no-op must not lock or authorize Group 2.');
			try {
				Territories::update('territory-1', array('status' => 'active'));
				self::fail('A manager with geometry-only scope created a cycle for another group by reactivating its territory.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status());
				self::assertSame('group_forbidden', $error->error_code());
			}
			self::assertSame('retired', $db->territory['status']);

			$db->lockedTerritory = array_replace($db->territory, array('status' => 'active'));
			try {
				Territories::update('territory-1', array('status' => 'retired'));
				self::fail('A trackability transition discovered after group-first locking was allowed to proceed.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('territory_visibility_changed', $error->error_code());
			}
			$db->lockedTerritory = null;
			$db->territory['status'] = 'active';
			$db->territory['locality'] = 'Static Group 1';
			$db->hasCurrentCycle = true;

			try {
				Territories::update(
					'territory-1',
					array(
						'allocationAssignedDate' => '2030-02-01',
						'expectedAllocationRevision' => $this->invoke('allocation_revision', $db->territory),
					)
				);
				self::fail('A manager with geometry-only scope changed dates for an inaccessible responsible group.');
			} catch (Domain_Error $error) {
				self::assertSame(403, $error->status());
				self::assertSame('group_forbidden', $error->error_code());
			}

			$db->territory['allocation_group_id'] = 1;
			$dateRevision = $this->invoke('allocation_revision', $db->territory);
			$dateResult = Territories::update(
				'territory-1',
				array(
					'allocationAssignedDate' => '2030-02-01',
					'allocationEstimatedCompletionDate' => '2030-03-15',
					'expectedAllocationRevision' => $dateRevision,
				)
			);
			self::assertSame('2030-02-01', $dateResult['allocationAssignedDate']);
			self::assertSame('2030-03-15', $dateResult['allocationEstimatedCompletionDate']);
			self::assertSame(array('id' => 'cycle-1', 'rowVersion' => 2), $dateResult['allocationCycleToken']);
			self::assertSame('2030-02-01', $db->updatedData['allocation_assigned_date']);
			self::assertSame('2030-03-15', $db->updatedData['allocation_estimated_completion_date']);
			self::assertSame('2030-02-01', $db->cycleUpdatedData['assigned_date']);
			self::assertSame('2030-03-15', $db->cycleUpdatedData['estimated_completion_date']);

			$dateOnlyQueries = array_column($db->getVarQueries, 'query');
			self::assertSame(
				array(),
				array_values(array_filter($dateOnlyQueries, static fn (string $query): bool => str_contains($query, 'territory_assignments'))),
				'A date-only edit must not read or conflict with Issue territory history.'
			);
			self::assertSame(
				array(array('wp_clm_groups', 1)),
				array_column($db->getVarQueries, 'args'),
				'Date-only edits authorize the current responsible group, so each must lock that group first.'
			);

			$db->lockedTerritory = array_replace($db->territory, array('allocation_group_id' => 2));
			try {
				Territories::update('territory-1', array('status' => 'retired'));
				self::fail('A hide request cancelled a cycle created by a concurrent reallocation.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('territory_allocation_changed', $error->error_code());
			}
			self::assertSame('active', $db->territory['status']);

			$db->lockedTerritory = array_replace($db->territory, array('allocation_group_id' => 2));
			try {
				Territories::update(
					'territory-1',
					array(
						'allocationEstimatedCompletionDate' => '2030-04-01',
						'expectedAllocationRevision' => $this->invoke('allocation_revision', $db->territory),
					)
				);
				self::fail('A stale date-only edit was applied to a concurrently reallocated territory.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('territory_allocation_changed', $error->error_code());
			}
			self::assertSame('2030-03-15', $db->updatedData['allocation_estimated_completion_date']);

			$db->lockedTerritory = array_replace($db->territory, array('allocation_estimated_completion_date' => '2030-05-01'));
			try {
				Territories::update(
					'territory-1',
					array(
						'allocationEstimatedCompletionDate' => '2030-04-01',
						'expectedAllocationRevision' => $this->invoke('allocation_revision', $db->territory),
					)
				);
				self::fail('A stale date-only edit was applied over concurrently changed allocation dates.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('territory_allocation_changed', $error->error_code());
				self::assertStringContainsString('allocation or its dates changed', $error->getMessage());
			}
			self::assertSame('2030-03-15', $db->updatedData['allocation_estimated_completion_date']);

			$db->lockedTerritory = null;
			$clearRevision = $this->invoke('allocation_revision', $db->territory);
			Territories::update(
				'territory-1',
				array(
					'allocationAssignedDate' => null,
					'allocationEstimatedCompletionDate' => null,
					'expectedAllocationRevision' => $clearRevision,
				)
			);
			self::assertArrayHasKey('assigned_date', $db->cycleUpdatedData);
			self::assertArrayHasKey('estimated_completion_date', $db->cycleUpdatedData);
			self::assertNull($db->cycleUpdatedData['assigned_date']);
			self::assertNull($db->cycleUpdatedData['estimated_completion_date']);
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}

		$update = $this->methodSource('update');
		self::assertStringContainsString(
			"'none' !== \$trackability_transition && 'unassigned' !== \$expected_allocation['type'] ? \$expected_allocation['groupId'] : null",
			$update
		);
		self::assertStringContainsString('self::trackable_state( $locked ) !== $expected_trackable', $update);
		$rowLock = strpos($update, 'SELECT * FROM %i WHERE id = %s FOR UPDATE');
		$lockedScope = strpos($update, 'self::require_allocation_scope( $locked_allocation )');
		$cycleSync = strpos($update, 'Territory_Allocation_Cycles::synchronize_locked');
		self::assertIsInt($rowLock);
		self::assertIsInt($lockedScope);
		self::assertIsInt($cycleSync);
		self::assertTrue($rowLock < $lockedScope && $lockedScope < $cycleSync);
	}

	public function test_unassigned_territory_numbers_are_checked_under_a_transaction_lock(): void {
		$original = $GLOBALS['wpdb'];
		$db = new UnassignedTerritoryNumberWpdb();
		$GLOBALS['wpdb'] = $db;
		try {
			\CLM\OverseerSuite\Domain\Db::transaction(
				function (): void {
					$this->invoke('lock_unassigned_number_namespace');
					$this->invoke('assert_unassigned_number_available', 12, 'territory-unassigned');
				}
			);
			self::assertStringContainsString('SELECT id FROM %i ORDER BY id LIMIT 1 FOR UPDATE', $db->prepared[0]['query']);
			self::assertStringNotContainsString('active = 1', $db->prepared[0]['query']);
			self::assertStringNotContainsString('deleted_at', $db->prepared[0]['query']);
			self::assertStringContainsString('group_id IS NULL AND number = %d', $db->prepared[1]['query']);
			self::assertStringContainsString('FOR UPDATE', $db->prepared[1]['query']);
			self::assertSame(12, $db->prepared[1]['args'][1]);

			$db->duplicateId = 'territory-other';
			try {
				\CLM\OverseerSuite\Domain\Db::transaction(
					function (): void {
						$this->invoke('lock_unassigned_number_namespace');
						$this->invoke('assert_unassigned_number_available', 12, 'territory-unassigned');
					}
				);
				self::fail('Expected a duplicate unassigned territory number to be rejected.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('territory_number_conflict', $error->error_code());
			}
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_unassigned_territory_number_check_fails_closed_without_a_lock_anchor(): void {
		$original = $GLOBALS['wpdb'];
		$db = new UnassignedTerritoryNumberWpdb();
		$db->anchorId = null;
		$GLOBALS['wpdb'] = $db;
		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('namespace could not be locked');
			\CLM\OverseerSuite\Domain\Db::transaction(
				fn (): mixed => $this->invoke('lock_unassigned_number_namespace')
			);
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_boundaries_drawn_checklist_is_strictly_validated_and_shaped(): void {
		$id = 'territory-boundary-checklist';
		$current = array(
			'id' => $id,
			'group_id' => 7,
			'number' => 8,
			'locality' => 'Ardley South',
			'territory_type' => 'house_to_house',
			'status' => 'active',
			'is_exception' => 0,
			'boundaries_drawn' => 0,
			'geometry_encrypted' => Security::encrypt_json(
				array('coordinates' => array(), 'highlightedRoads' => array()),
				'territory.geometry',
				$id,
				7
			),
			'private_payload_encrypted' => Security::encrypt_json(
				array('notes' => '', 'exceptionReason' => ''),
				'territory.private',
				$id,
				7
			),
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-01 00:00:00',
		);

		self::assertSame(
			1,
			$this->invoke('values', array('boundariesDrawn' => true), false, $id, 7, $current)['boundaries_drawn']
		);
		self::assertSame(
			0,
			$this->invoke('values', array('boundariesDrawn' => false), false, $id, 7, $current)['boundaries_drawn']
		);
		self::assertArrayNotHasKey(
			'boundaries_drawn',
			$this->invoke('values', array('locality' => 'Updated'), false, $id, 7, $current)
		);
		self::assertSame(
			0,
			$this->invoke(
				'values',
				array(
					'number' => 9,
					'locality' => 'Clearview Glen West',
					'coordinates' => array(
						array('lat' => -29.8, 'lng' => 10.8),
						array('lat' => -29.8, 'lng' => 10.9),
						array('lat' => -29.9, 'lng' => 10.9),
					),
				),
				true,
				'new-territory',
				7,
				array()
			)['boundaries_drawn']
		);

		try {
			$this->invoke('values', array('boundariesDrawn' => 'true'), false, $id, 7, $current);
			self::fail('Expected a text checklist value to be rejected.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('boundariesDrawn', $error->getMessage());
		}

		$current['boundaries_drawn'] = 1;
		self::assertTrue($this->invoke('shape', $current)['boundariesDrawn']);
		self::assertTrue($this->invoke('shape_summary', $current)['boundariesDrawn']);
		$current['has_assignment_history'] = 1;
		self::assertArrayNotHasKey('hasAssignmentHistory', $this->invoke('shape_summary', $current));

		$list = $this->methodSource('list');
		self::assertStringContainsString('t.is_exception,t.boundaries_drawn,', $list);
		self::assertStringContainsString('t.allocation_type,t.allocation_group_id,t.allocation_purpose,', $list);
		self::assertStringNotContainsString('has_assignment_history', $list);
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString("'allocationType', 'allocationGroupId', 'allocationPurpose'", $routes);
		self::assertStringContainsString("'isException', 'boundariesDrawn', 'exceptionReason'", $routes);
	}

	public function test_name_only_boundary_update_migrates_legacy_geometry_before_clearing_it(): void {
		$id = 'boundary-1';
		$current = array(
			'id' => $id,
			'group_id' => 7,
			'coordinates' => '[{"lat":-26.1,"lng":28.1},{"lat":-26.1,"lng":28.2},{"lat":-26.2,"lng":28.2}]',
			'geometry_encrypted' => '',
		);

		$data = $this->invoke('boundary_update_values', $current, array('name' => 'Renamed'), $id);

		self::assertSame('Renamed', $data['name']);
		self::assertNull($data['coordinates']);
		self::assertNull($data['group_id']);
		self::assertSame('congregation', $data['scope_key']);
		$geometry = Security::decrypt_json($data['geometry_encrypted'], 'territory.geometry', $id, null);
		self::assertCount(3, $geometry['coordinates']);
		self::assertSame(-26.1, $geometry['coordinates'][0]['lat']);
	}

	public function test_runtime_boundary_read_and_name_only_update_recover_a_late_group_bound_envelope(): void {
		$id = 'boundary-late-writer';
		$geometry = array(
			'coordinates' => array(
				array('lat' => -26.1, 'lng' => 28.1),
				array('lat' => -26.1, 'lng' => 28.2),
				array('lat' => -26.2, 'lng' => 28.2),
			),
		);
		$current = array(
			'id' => $id,
			'group_id' => 7,
			'scope_key' => 'congregation',
			'geometry_encrypted' => Security::encrypt_json($geometry, 'territory.geometry', $id, 7),
			'coordinates' => null,
		);

		self::assertSame($geometry, $this->invoke('boundary_geometry', $current));
		$data = $this->invoke('boundary_update_values', $current, array('name' => 'Renamed'), $id);

		self::assertNull($data['group_id']);
		self::assertSame('congregation', $data['scope_key']);
		self::assertNull($data['coordinates']);
		self::assertSame(
			$geometry,
			Security::decrypt_json($data['geometry_encrypted'], 'territory.geometry', $id, null)
		);
	}

	public function test_name_only_boundary_update_verifies_ciphertext_before_clearing_recovery_data(): void {
		$current = array(
			'id' => 'boundary-1',
			'group_id' => 7,
			'coordinates' => '[{"lat":-26.1,"lng":28.1},{"lat":-26.1,"lng":28.2},{"lat":-26.2,"lng":28.2}]',
			'geometry_encrypted' => '{tampered',
		);

		try {
			$this->invoke('boundary_update_values', $current, array('name' => 'Renamed'), 'boundary-1');
			self::fail('Expected corrupt canonical boundary geometry to retain the recovery copy.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('not valid JSON', $error->getMessage());
		}

		$source = $this->methodSource('boundary_update_values');
		$clearRecovery = strpos($source, "'coordinates'        => null");
		$verifyGeometry = strpos($source, '$geometry = self::boundary_geometry');
		self::assertIsInt($clearRecovery);
		self::assertIsInt($verifyGeometry);
		self::assertLessThan($clearRecovery, $verifyGeometry);
	}

	public function test_congregation_boundary_is_capability_scoped_and_has_no_group_api_contract(): void {
		foreach (array('boundaries', 'create_boundary', 'update_boundary', 'boundary', 'delete_boundary') as $method) {
			$source = $this->methodSource($method);
			self::assertStringContainsString('Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES )', $source, $method);
			self::assertStringNotContainsString('Security::require_group(', $source, $method);
			self::assertStringNotContainsString("['groupId']", $source, $method);
		}
		$summary = new ReflectionMethod(\CLM\OverseerSuite\Rest\Oversight::class, 'territory_boundary_summaries');
		$lines = file($summary->getFileName());
		self::assertIsArray($lines);
		$summarySource = implode('', array_slice($lines, $summary->getStartLine() - 1, $summary->getEndLine() - $summary->getStartLine() + 1));
		self::assertStringContainsString('Security::require_all_active_groups( Capabilities::MANAGE_TERRITORIES )', $summarySource);

		$create = $this->methodSource('create_boundary');
		self::assertStringContainsString("'scope_key'          => self::BOUNDARY_SCOPE", $create);
		self::assertStringContainsString("Security::encrypt_json( \$geometry, 'territory.geometry', \$id, null )", $create);
		self::assertStringContainsString("'boundary_exists'", $create);
		self::assertStringNotContainsString('lock_active_group_for_write', $create);

		$shape = $this->methodSource('shape_boundary');
		self::assertStringNotContainsString("'groupId'", $shape);
		self::assertStringContainsString('WHERE id = %s AND scope_key = %s', $this->methodSource('boundary_row'));
		self::assertStringNotContainsString('scope_key', $this->methodSource('row'));

		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString("Controller::body( \$r, array( 'name', 'coordinates' ), 524288 )", $routes);
		self::assertStringNotContainsString("array( 'groupId', 'name', 'coordinates' )", $routes);
		self::assertStringContainsString("'territory.boundary.reveal', 'congregation_boundary', (string) \$boundary['id'], null", $routes);
	}

	public function test_malformed_legacy_geometry_fails_without_producing_cleartext_nulls(): void {
		$current = array(
			'id' => 'territory-1',
			'group_id' => 7,
			'coordinates' => '{malformed',
			'highlighted_roads' => '[]',
			'geometry_encrypted' => '',
			'notes' => 'Preserve me',
			'exception_reason' => '',
			'private_payload_encrypted' => '',
		);

		try {
			$this->invoke('values', array('locality' => 'Updated'), false, 'territory-1', 7, $current);
			self::fail('Expected malformed stored legacy geometry to abort migration.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('were not changed', $error->getMessage());
		}
	}

	public function test_list_overflow_is_explicit_instead_of_silently_truncated(): void {
		$this->invoke('assert_list_within_limit', array_fill(0, 5000, array()), 'Territory list');
		$this->addToAssertionCount(1);

		try {
			$this->invoke('assert_list_within_limit', array_fill(0, 5001, array()), 'Territory list');
			self::fail('Expected list overflow to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('list_limit_exceeded', $error->error_code());
		}
	}

	public function test_move_and_delete_history_guard_fails_closed_on_a_database_read_error(): void {
		$original = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): false {
				unset($query);
				$this->last_error = 'forced territory history read failure';
				return false;
			}
		};

		try {
			$this->invoke('locked_assignment_history_exists', 'territory-1');
			self::fail('Expected an unreadable assignment-history guard to fail closed.');
		} catch (RuntimeException $error) {
			self::assertSame('Territory assignment history could not be verified safely.', $error->getMessage());
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_assignment_queries_enforce_active_status_without_rebinding_static_geometry_scope(): void {
		$create = $this->methodSource('create_assignment');
		$list = $this->methodSource('assignments');
		$detail = $this->methodSource('assignment');

		self::assertStringContainsString('SELECT id, group_id, allocation_type, allocation_group_id, allocation_purpose, status, is_exception FROM %i WHERE id = %s FOR UPDATE', $create);
		self::assertLessThan(strpos($create, '$wpdb->insert'), strpos($create, 'assert_assignable_territory'));
		self::assertStringContainsString("Security::audit( 'territory.assignment.create', 'territory_assignment', \$id, \$group_id )", $create);
		self::assertStringContainsString('t.id = a.territory_id', $list);
		self::assertStringNotContainsString('t.group_id = a.group_id', $list);
		self::assertStringContainsString('self::assignment_filters( $service_year, $territory_id )', $list);
		self::assertStringContainsString('LIMIT 5001', $list);
		self::assertStringContainsString('t.id = a.territory_id', $detail);
		self::assertStringNotContainsString('t.group_id = a.group_id', $detail);
		self::assertStringContainsString("Security::audit( 'territory.delete', 'territory', \$id, \$group_id )", $this->methodSource('delete'));
	}

	public function test_assignment_mutations_recheck_the_territory_overseer_contract_after_their_row_locks(): void {
		foreach (array('create_assignment', 'update_assignment') as $method) {
			$source = $this->methodSource($method);
			$transaction = strpos($source, 'Db::transaction(');
			// create_assignment() also serves a territory servant's phone, through
			// helpers that make the same WordPress checks (asserted below).
			$groupLock = 'create_assignment' === $method
				? strpos($source, 'self::lock_manager_group_for_write( $expected_group_id )')
				: strpos($source, "Security::lock_active_group_for_write( \$expected_group_id, 'clm_manage_territories' )");
			$rowLock = 'create_assignment' === $method
				? strpos($source, 'FOR UPDATE')
				: strpos($source, 'locked_assignment_context');
			$scope = 'create_assignment' === $method
				? strpos($source, 'self::require_manager_group( $group_id )', $rowLock)
				: strpos($source, "Security::require_group( \$group_id, 'clm_manage_territories' )", $rowLock);
			$role = false === $scope ? false : strpos($source, 'self::resolve_assignee(', $scope);
			$write = false === $role ? false : ('create_assignment' === $method
				? strpos($source, '$wpdb->insert', $role)
				: strpos($source, '$wpdb->update', $role));

			self::assertIsInt($transaction, $method);
			self::assertIsInt($groupLock, $method);
			self::assertIsInt($rowLock, $method);
			self::assertIsInt($scope, $method);
			self::assertIsInt($role, $method);
			self::assertIsInt($write, $method);
			self::assertTrue(
				$transaction < $groupLock && $groupLock < $rowLock && $rowLock < $scope && $scope < $role && $role < $write,
				$method . ' must lock the active group before owned rows, then recheck scope and the assignee contract before writing.'
			);
		}

		// Without a servant device the helpers are exactly the WordPress checks.
		self::assertStringContainsString("Security::lock_active_group_for_write( \$group_id, 'clm_manage_territories' );", $this->methodSource('lock_manager_group_for_write'));
		self::assertStringContainsString("Security::require_group( \$group_id, 'clm_manage_territories' );", $this->methodSource('require_manager_group'));
		self::assertStringContainsString("Security::require_scope( \$group_id, 'clm_manage_territories' );", $this->methodSource('require_manager_scope'));
		self::assertStringContainsString("Security::require_cap( 'clm_manage_territories' );", $this->methodSource('require_manager'));

		$resolver = $this->methodSource('resolve_assignee');
		self::assertStringContainsString('Capabilities::is_territory_overseer( $user )', $resolver);
		self::assertStringContainsString('revoked_at IS NULL', $resolver);
		self::assertStringContainsString('Db::has_error()', $resolver);
		self::assertStringContainsString('group_not_assignable', $resolver);
	}

	public function test_secretary_cannot_be_selected_for_territory_assignment_mutations(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$cases = array(
			Capabilities::ROLE_SECRETARY => Capabilities::secretary_defaults(),
		);
		$actorId = 970001;

		try {
			foreach ($cases as $role => $capabilities) {
				$actor = new WP_User(
					$actorId,
					array(Capabilities::ROLE_SERVICE_OVERSEER),
					array_fill_keys(Capabilities::service_overseer_defaults(), true)
				);
				$candidate = new WP_User(
					$actor->ID + 1,
					array($role),
					array_fill_keys($capabilities, true)
				);
				$actor->display_name = 'Service Overseer';
				$candidate->display_name = 'Ineligible Candidate';
				$GLOBALS['clm_test_users'][$actor->ID] = $actor;
				$GLOBALS['clm_test_users'][$candidate->ID] = $candidate;
				$GLOBALS['clm_test_current_user_id'] = $actor->ID;

				foreach (
					array(
						'create' => static fn (): array => Territories::create_assignment(
							array(
								'territoryId' => 'territory-1',
								'overseerUserId' => $candidate->ID,
								'serviceYear' => '2030',
								'dateAssigned' => '2030-01-01',
							)
						),
						'update' => static fn (): array => Territories::update_assignment(
							'assignment-1',
							array('overseerUserId' => $candidate->ID)
						),
					) as $mutation => $callback
				) {
					$db = new TerritoryAssignmentMutationWpdb();
					$GLOBALS['wpdb'] = $db;
					try {
						$callback();
						self::fail($role . ' must not be selected by the ' . $mutation . ' mutation.');
					} catch (Domain_Error $error) {
						self::assertSame(409, $error->status(), $role . ' ' . $mutation);
						self::assertSame('overseer_not_eligible', $error->error_code(), $role . ' ' . $mutation);
					}
					self::assertFalse($db->wrote, $role . ' ' . $mutation);
					self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $db->transactionQueries, $role . ' ' . $mutation);
				}
				$actorId += 2;
			}
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}
	}

	public function test_group_overseer_can_be_selected_for_territory_assignment_mutations_inside_their_group(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$actor = new WP_User(
			970101,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		$candidate = new WP_User(
			970102,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array_fill_keys(Capabilities::overseer_defaults(), true)
		);
		$actor->display_name = 'Service Overseer';
		$candidate->display_name = 'Group Overseer';
		$GLOBALS['clm_test_users'][$actor->ID] = $actor;
		$GLOBALS['clm_test_users'][$candidate->ID] = $candidate;
		$GLOBALS['clm_test_current_user_id'] = $actor->ID;

		try {
			foreach (
				array(
					'create' => static fn (): array => Territories::create_assignment(
						array(
							'territoryId' => 'territory-1',
							'overseerUserId' => $candidate->ID,
							'serviceYear' => '2030',
							'dateAssigned' => '2030-01-01',
						)
					),
					'update' => static fn (): array => Territories::update_assignment(
						'assignment-1',
						array('overseerUserId' => $candidate->ID)
					),
				) as $mutation => $callback
			) {
				$db = new TerritoryAssignmentMutationWpdb();
				$GLOBALS['wpdb'] = $db;
				$callback();
				self::assertTrue($db->wrote, $mutation);
				self::assertContains('COMMIT', $db->transactionQueries, $mutation);
				self::assertNotContains('ROLLBACK', $db->transactionQueries, $mutation);
			}
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}
	}

	public function test_group_allocation_is_the_default_assignee_and_snapshots_the_active_group_label(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$actor = new WP_User(
			970501,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		$actor->display_name = 'Service Overseer';
		$GLOBALS['clm_test_users'][$actor->ID] = $actor;
		$GLOBALS['clm_test_current_user_id'] = $actor->ID;

		try {
			$db = new TerritoryAssignmentMutationWpdb();
			$db->allocationPurpose = 'memorial_campaign';
			$GLOBALS['wpdb'] = $db;
			Territories::create_assignment(
				array(
					'territoryId' => 'territory-1',
					'serviceYear' => '2030',
					'dateAssigned' => '2030-01-01',
				)
			);
			self::assertTrue($db->wrote);
			self::assertSame('group', $db->insertedData['assignee_type']);
			self::assertSame('memorial_campaign', $db->insertedData['allocation_purpose']);
			self::assertNull($db->insertedData['overseer_user_id']);
			self::assertSame('Group Seven', $db->insertedData['overseer_name']);
			self::assertContains('COMMIT', $db->transactionQueries);

			$db = new TerritoryAssignmentMutationWpdb();
			$db->groupLabel = null;
			$GLOBALS['wpdb'] = $db;
			try {
				Territories::create_assignment(
					array(
						'territoryId' => 'territory-1',
						'serviceYear' => '2030',
						'dateAssigned' => '2030-01-01',
					)
				);
				self::fail('Expected an inactive group to be rejected as an assignee.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('group_not_assignable', $error->error_code());
			}
			self::assertFalse($db->wrote);

			$db = new TerritoryAssignmentMutationWpdb();
			$db->groupLabelReadError = true;
			$GLOBALS['wpdb'] = $db;
			try {
				Territories::create_assignment(
					array(
						'territoryId' => 'territory-1',
						'serviceYear' => '2030',
						'dateAssigned' => '2030-01-01',
					)
				);
				self::fail('Expected a group-label database failure to remain a system error.');
			} catch (RuntimeException $error) {
				self::assertSame('The active territory group label could not be read.', $error->getMessage());
			}
			self::assertFalse($db->wrote);
			self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $db->transactionQueries);
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}
	}

	public function test_circuit_overseer_assignment_is_recorded_by_required_name_without_a_platform_account(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$actor = new WP_User(
			970601,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		$actor->display_name = 'Service Overseer';
		$GLOBALS['clm_test_users'][$actor->ID] = $actor;
		$GLOBALS['clm_test_current_user_id'] = $actor->ID;

		try {
			$db = new TerritoryAssignmentMutationWpdb();
			$GLOBALS['wpdb'] = $db;
			Territories::create_assignment(
				array(
					'territoryId' => 'territory-1',
					'assigneeType' => 'circuit_overseer',
					'circuitOverseerName' => 'Br. Circuit Overseer',
					'serviceYear' => '2030',
					'dateAssigned' => '2030-01-01',
				)
			);
			self::assertTrue($db->wrote);
			self::assertSame('circuit_overseer', $db->insertedData['assignee_type']);
			self::assertNull($db->insertedData['overseer_user_id']);
			self::assertSame('Br. Circuit Overseer', $db->insertedData['overseer_name']);

			$db = new TerritoryAssignmentMutationWpdb();
			$GLOBALS['wpdb'] = $db;
			try {
				Territories::create_assignment(
					array(
						'territoryId' => 'territory-1',
						'assigneeType' => 'circuit_overseer',
						'serviceYear' => '2030',
						'dateAssigned' => '2030-01-01',
					)
				);
				self::fail('Expected a circuit overseer assignment without a name to be rejected.');
			} catch (Domain_Error $error) {
				self::assertSame('circuitOverseerName is required.', $error->getMessage());
			}
			self::assertFalse($db->wrote);
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}
	}

	public function test_assignee_identity_fields_infer_one_type_and_reject_conflicts(): void {
		self::assertSame(
			'overseer',
			$this->invoke('assignee_type', array('overseerUserId' => 81))
		);
		self::assertSame(
			'circuit_overseer',
			$this->invoke('assignee_type', array('circuitOverseerName' => 'Br. Circuit'))
		);

		foreach (
			array(
				'both identities' => array('overseerUserId' => 81, 'circuitOverseerName' => 'Br. Circuit'),
				'group with overseer identity' => array('assigneeType' => 'group', 'overseerUserId' => 81),
				'overseer with circuit identity' => array('assigneeType' => 'overseer', 'circuitOverseerName' => 'Br. Circuit'),
			) as $case => $input
		) {
			try {
				$this->invoke('assignee_type', $input);
				self::fail('Expected conflicting assignee fields to be rejected: ' . $case);
			} catch (Domain_Error $error) {
				self::assertSame('assignee_fields_conflict', $error->error_code(), $case);
			}
		}
	}

	public function test_update_can_move_an_assignment_between_group_overseer_and_circuit_overseer_assignees(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$actor = new WP_User(
			970701,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		$actor->display_name = 'Service Overseer';
		$GLOBALS['clm_test_users'][$actor->ID] = $actor;
		$GLOBALS['clm_test_current_user_id'] = $actor->ID;

		try {
			$db = new TerritoryAssignmentMutationWpdb();
			$GLOBALS['wpdb'] = $db;
			Territories::update_assignment('assignment-1', array('assigneeType' => 'group'));
			self::assertTrue($db->wrote);
			self::assertSame('group', $db->updatedData['assignee_type']);
			self::assertNull($db->updatedData['overseer_user_id']);
			self::assertSame('Group Seven', $db->updatedData['overseer_name']);

			$db = new TerritoryAssignmentMutationWpdb();
			$GLOBALS['wpdb'] = $db;
			Territories::update_assignment(
				'assignment-1',
				array(
					'assigneeType' => 'circuit_overseer',
					'circuitOverseerName' => 'Br. Circuit Overseer',
				)
			);
			self::assertTrue($db->wrote);
			self::assertSame('circuit_overseer', $db->updatedData['assignee_type']);
			self::assertNull($db->updatedData['overseer_user_id']);
			self::assertSame('Br. Circuit Overseer', $db->updatedData['overseer_name']);

			$db = new TerritoryAssignmentMutationWpdb();
			$db->assigneeType = 'group';
			$GLOBALS['wpdb'] = $db;
			Territories::update_assignment(
				'assignment-1',
				array('circuitOverseerName' => 'Br. Inferred Circuit Overseer')
			);
			self::assertSame('circuit_overseer', $db->updatedData['assignee_type']);
			self::assertSame('Br. Inferred Circuit Overseer', $db->updatedData['overseer_name']);

			$db = new TerritoryAssignmentMutationWpdb();
			$db->assigneeType = 'group';
			$GLOBALS['wpdb'] = $db;
			try {
				Territories::update_assignment('assignment-1', array('assigneeType' => 'circuit_overseer'));
				self::fail('Switching to a circuit overseer must require a new circuit overseer name.');
			} catch (Domain_Error $error) {
				self::assertSame('circuitOverseerName is required.', $error->getMessage());
			}
			self::assertFalse($db->wrote);
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}
	}

	public function test_reopening_revalidates_the_existing_holder_role_and_group_scope(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$actor = new WP_User(
			970301,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		$actor->display_name = 'Service Overseer';
		$GLOBALS['clm_test_users'][$actor->ID] = $actor;
		$GLOBALS['clm_test_current_user_id'] = $actor->ID;

		try {
			foreach (
				array(
					'ineligible role' => array(
						'holder' => new WP_User(
							800,
							array(Capabilities::ROLE_SECRETARY),
							array_fill_keys(Capabilities::secretary_defaults(), true)
						),
						'scope' => true,
						'code' => 'overseer_not_eligible',
					),
					'revoked scope' => array(
						'holder' => new WP_User(
							800,
							array(Capabilities::ROLE_GROUP_OVERSEER),
							array_fill_keys(Capabilities::overseer_defaults(), true)
						),
						'scope' => false,
						'code' => 'overseer_group_mismatch',
					),
				) as $case => $fixture
			) {
				$db = new TerritoryAssignmentMutationWpdb();
				$db->dateCompleted = '2030-02-01';
				$db->scopeAvailable = $fixture['scope'];
				$GLOBALS['wpdb'] = $db;
				$GLOBALS['clm_test_users'][800] = $fixture['holder'];

				try {
					Territories::update_assignment('assignment-1', array('dateCompleted' => null));
					self::fail('Expected reopen to reject the former holder: ' . $case);
				} catch (Domain_Error $error) {
					self::assertSame(409, $error->status(), $case);
					self::assertSame($fixture['code'], $error->error_code(), $case);
				}
				self::assertFalse($db->wrote, $case);
				self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $db->transactionQueries, $case);
			}

			$db = new TerritoryAssignmentMutationWpdb();
			$db->dateCompleted = '2030-02-01';
			$db->assigneeType = 'group';
			$db->groupActive = false;
			$GLOBALS['wpdb'] = $db;
			try {
				Territories::update_assignment('assignment-1', array('dateCompleted' => null));
				self::fail('Expected reopen to reject a group allocation after the group became inactive.');
			} catch (Domain_Error $error) {
				self::assertSame('group_inactive', $error->error_code());
			}
			self::assertFalse($db->wrote);

			$db = new TerritoryAssignmentMutationWpdb();
			$db->dateCompleted = '2030-02-01';
			$db->assigneeType = 'circuit_overseer';
			$db->overseerName = '';
			$GLOBALS['wpdb'] = $db;
			try {
				Territories::update_assignment('assignment-1', array('dateCompleted' => null));
				self::fail('Expected reopen to reject an invalid stored circuit overseer name.');
			} catch (Domain_Error $error) {
				self::assertSame('circuitOverseerName is required.', $error->getMessage());
			}
			self::assertFalse($db->wrote);
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}

		self::assertStringContainsString(
			'$validate_assignee = $assignee_changed || null === $date_completed',
			$this->methodSource('update_assignment')
		);
	}

	public function test_reopening_rejects_history_from_a_previous_responsibility_group(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$actor = new WP_User(
			970305,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		$holder = new WP_User(
			800,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array_fill_keys(Capabilities::overseer_defaults(), true)
		);
		$GLOBALS['clm_test_users'][$actor->ID] = $actor;
		$GLOBALS['clm_test_users'][$holder->ID] = $holder;
		$GLOBALS['clm_test_current_user_id'] = $actor->ID;

		try {
			$db = new TerritoryAssignmentMutationWpdb();
			$db->dateCompleted = '2030-02-01';
			$db->allocationGroupId = 8;
			$GLOBALS['wpdb'] = $db;
			try {
				Territories::update_assignment('assignment-1', array('dateCompleted' => null));
				self::fail('History from Group 7 was reopened after responsibility moved to Group 8.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('assignment_allocation_changed', $error->error_code());
			}
			self::assertFalse($db->wrote);
			self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $db->transactionQueries);

			$db = new TerritoryAssignmentMutationWpdb();
			$db->dateCompleted = '2030-02-01';
			$db->assigneeType = 'group';
			$db->allocationPurpose = 'memorial_campaign';
			$db->assignmentAllocationPurpose = 'convention_campaign';
			$GLOBALS['wpdb'] = $db;
			try {
				Territories::update_assignment('assignment-1', array('dateCompleted' => null));
				self::fail('History for a convention campaign was reopened as a memorial campaign.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('assignment_allocation_changed', $error->error_code());
			}
			self::assertFalse($db->wrote);
			self::assertSame(array('START TRANSACTION', 'ROLLBACK'), $db->transactionQueries);
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}
	}

	public function test_legacy_name_only_assignment_can_be_completed_without_user_revalidation(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$actor = new WP_User(
			970801,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::service_overseer_defaults(), true)
		);
		$actor->display_name = 'Service Overseer';
		$GLOBALS['clm_test_users'][$actor->ID] = $actor;
		$GLOBALS['clm_test_current_user_id'] = $actor->ID;
		$db = new TerritoryAssignmentMutationWpdb();
		$db->assigneeType = 'overseer';
		$db->overseerUserId = null;
		$db->overseerName = 'Imported legacy overseer';

		try {
			$GLOBALS['wpdb'] = $db;
			Territories::update_assignment('assignment-1', array('dateCompleted' => '2030-02-01'));
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}

		self::assertTrue($db->wrote);
		self::assertSame('2030-02-01', $db->updatedData['date_completed']);
		self::assertArrayNotHasKey('overseer_user_id', $db->updatedData);
		self::assertContains('COMMIT', $db->transactionQueries);
	}

	public function test_assignment_projection_keeps_non_user_assignees_nullable(): void {
		$assignment = $this->invoke(
			'shape_assignment',
			array(
				'id' => 'assignment-group',
				'territory_id' => 'territory-1',
				'group_id' => 7,
				'allocation_purpose' => 'convention_campaign',
				'territory_number' => 1,
				'territory_locality' => 'North',
				'territory_type' => 'house_to_house',
				'assignee_type' => 'group',
				'overseer_user_id' => null,
				'overseer_name' => 'Group Seven',
				'service_year' => '2030',
				'date_assigned' => '2030-01-01',
				'date_completed' => null,
				'created_at' => '2030-01-01 00:00:00',
				'updated_at' => '2030-01-01 00:00:00',
			)
		);

		self::assertNull($assignment['overseerUserId']);
		self::assertSame('group', $assignment['assigneeType']);
		self::assertSame('convention_campaign', $assignment['allocationPurpose']);
	}

	public function test_group_overseer_lists_eligible_direct_and_group_allocated_cards_without_private_fields(): void {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$userId = 970201;
		$user = new WP_User(
			$userId,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array_fill_keys(Capabilities::overseer_defaults(), true)
		);
		$wpdb = new AssignedTerritoryCardsWpdb();
		$wpdb->assignedRows = array(
			array(
				'assignment_id' => 'assignment-mine',
				'territory_id' => 'territory-7',
				'group_id' => 7,
				'allocation_purpose' => 'memorial_campaign',
				'assignee_type' => 'group',
				'service_year' => '2031',
				'date_assigned' => '2030-09-10',
				'territory_number' => '14',
				'territory_locality' => 'North',
				'territory_type' => 'letter_writing',
				'group_label' => 'Group 7',
			),
		);

		try {
			$GLOBALS['wpdb'] = $wpdb;
			$GLOBALS['clm_test_users'][$userId] = $user;
			$GLOBALS['clm_test_current_user_id'] = $userId;
			Access::refresh_user_groups($userId);

			$cards = Territories::assigned_cards();
		} finally {
			$GLOBALS['wpdb'] = $originalWpdb;
			$GLOBALS['clm_test_users'] = $originalUsers;
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
		}

		self::assertSame(
			array(
				array(
					'assignmentId' => 'assignment-mine',
					'territoryId' => 'territory-7',
					'groupId' => 7,
					'allocationPurpose' => 'memorial_campaign',
					'groupLabel' => 'Group 7',
					'number' => 14,
					'locality' => 'North',
					'territoryType' => 'letter_writing',
					'assigneeType' => 'group',
					'serviceYear' => '2031',
					'dateAssigned' => '2030-09-10',
				),
			),
			$cards
		);
		self::assertCount(1, $wpdb->resultQueries);
		$query = $wpdb->resultQueries[0];
		self::assertStringContainsString("((a.assignee_type = 'overseer' AND a.overseer_user_id = %d) OR a.assignee_type = 'group')", $query['query']);
		self::assertStringContainsString('a.assignee_type', $query['query']);
		self::assertStringContainsString('a.date_completed IS NULL', $query['query']);
		self::assertStringContainsString("t.status = 'active' AND t.is_exception = 0", $query['query']);
		self::assertStringContainsString('t.id = a.territory_id', $query['query']);
		self::assertStringNotContainsString('t.group_id = a.group_id', $query['query']);
		self::assertStringContainsString('g.active = 1 AND g.deleted_at IS NULL', $query['query']);
		self::assertStringNotContainsString('geometry_encrypted', $query['query']);
		self::assertStringNotContainsString('private_payload_encrypted', $query['query']);
		self::assertSame($userId, $query['args'][3]);
		self::assertSame(7, $query['args'][4]);
	}

	public function test_mobile_group_overseer_can_request_a_specific_card(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->territoryRow = array(
			'id' => 'territory-7',
			'group_id' => 7,
			'allocation_type' => 'service_group',
			'allocation_group_id' => 7,
			'status' => 'active',
			'is_exception' => 0,
		);
		$wpdb->openAssignmentId = null;
		$wpdb->openRequestId = null;
		$wpdb->requestRow = array(
			'id' => 'request-1',
			'territory_id' => 'territory-7',
			'group_id' => 7,
			'requested_by' => 970301,
			'note' => 'Please may we work this card?',
			'status' => 'open',
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-01 00:00:00',
			'resolved_at' => null,
			'territory_number' => 14,
			'territory_locality' => 'North',
			'territory_type' => 'business',
		);
		$userId = $this->authorizeMobileGroupOverseer( $wpdb, 970301 );

		$request = Territories::mobile_create_request(
			array(
				'territoryId' => 'territory-7',
				'groupId' => 7,
				'note' => 'Please may we work this card?',
			)
		);

		self::assertSame( 'open', $request['status'] );
		self::assertSame( 7, $request['groupId'] );
		self::assertSame( 'territory-7', $request['territoryId'] );
		self::assertSame( 14, $request['territoryNumber'] );
		$insert = null;
		foreach ( $wpdb->inserts as $row ) {
			if ( str_contains( (string) $row['table'], 'territory_requests' ) ) {
				$insert = $row['data'];
			}
		}
		self::assertIsArray( $insert );
		self::assertSame( 'open', $insert['status'] );
		self::assertSame( 7, $insert['group_id'] );
		self::assertSame( $userId, $insert['requested_by'] );
		unset( $userId );
	}

	public function test_mobile_request_rejects_a_duplicate_open_request(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->territoryRow = array(
			'id' => 'territory-7',
			'group_id' => 7,
			'allocation_type' => 'service_group',
			'allocation_group_id' => 7,
			'status' => 'active',
			'is_exception' => 0,
		);
		$wpdb->openAssignmentId = null;
		$wpdb->openRequestId = 'request-existing';
		$this->authorizeMobileGroupOverseer( $wpdb, 970302 );

		try {
			Territories::mobile_create_request(
				array(
					'territoryId' => 'territory-7',
					'groupId' => 7,
					'note' => '',
				)
			);
			self::fail( 'A duplicate open territory request was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'duplicate_request', $error->error_code() );
		}
	}

	public function test_mobile_request_rejects_a_card_issued_by_another_group(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->territoryRow = array(
			'id' => 'territory-9',
			'group_id' => 9,
			'allocation_type' => 'service_group',
			'allocation_group_id' => 9,
			'status' => 'active',
			'is_exception' => 0,
		);
		$this->authorizeMobileGroupOverseer( $wpdb, 970307 );

		try {
			Territories::mobile_create_request(
				array(
					'territoryId' => 'territory-9',
					'groupId' => 7,
					'note' => '',
				)
			);
			self::fail( 'A card issued by another group was requested.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'territory_not_in_group', $error->error_code() );
		}
		self::assertSame( array(), $wpdb->inserts );
	}

	public function test_mobile_request_rejects_a_card_without_a_service_group(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->territoryRow = array(
			'id' => 'territory-co',
			'group_id' => 7,
			'allocation_type' => 'circuit_overseer',
			'allocation_group_id' => null,
			'status' => 'active',
			'is_exception' => 0,
		);
		$this->authorizeMobileGroupOverseer( $wpdb, 970308 );

		try {
			Territories::mobile_create_request(
				array(
					'territoryId' => 'territory-co',
					'groupId' => 7,
					'note' => '',
				)
			);
			self::fail( 'A card outside service-group responsibility was requested.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 'territory_not_in_group', $error->error_code() );
		}
		self::assertSame( array(), $wpdb->inserts );
	}

	public function test_mobile_request_cards_show_free_cards_and_current_holders(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$userId = $this->authorizeMobileGroupOverseer( $wpdb, 970309 );
		$wpdb->requestCardRows = array(
			array(
				'territory_id' => 'territory-1',
				'territory_number' => 1,
				'territory_locality' => 'North',
				'territory_type' => 'house_to_house',
				'group_id' => 7,
				'assignee_type' => null,
				'overseer_user_id' => null,
				'overseer_name' => null,
				'date_assigned' => null,
				'open_requests' => 0,
			),
			array(
				'territory_id' => 'territory-2',
				'territory_number' => 2,
				'territory_locality' => '',
				'territory_type' => 'house_to_house',
				'group_id' => 7,
				'assignee_type' => 'overseer',
				'overseer_user_id' => 41,
				'overseer_name' => 'Brother Smith',
				'date_assigned' => '2030-08-03',
				'open_requests' => 0,
			),
			array(
				'territory_id' => 'territory-3',
				'territory_number' => 3,
				'territory_locality' => 'South',
				'territory_type' => 'house_to_house',
				'group_id' => 7,
				'assignee_type' => 'overseer',
				'overseer_user_id' => $userId,
				'overseer_name' => 'Me',
				'date_assigned' => '2030-08-04',
				'open_requests' => 0,
			),
			array(
				'territory_id' => 'territory-4',
				'territory_number' => 4,
				'territory_locality' => null,
				'territory_type' => 'house_to_house',
				'group_id' => 7,
				'assignee_type' => 'circuit_overseer',
				'overseer_user_id' => null,
				'overseer_name' => 'Circuit Overseer',
				'date_assigned' => '2030-08-05',
				'open_requests' => 0,
			),
			array(
				'territory_id' => 'territory-5',
				'territory_number' => 5,
				'territory_locality' => 'East',
				'territory_type' => 'business',
				'group_id' => 7,
				'assignee_type' => null,
				'overseer_user_id' => null,
				'overseer_name' => null,
				'date_assigned' => null,
				'open_requests' => 1,
			),
		);

		$cards = Territories::mobile_request_cards();

		self::assertCount( 5, $cards );
		self::assertNull( $cards[0]['holder'] );
		self::assertFalse( $cards[0]['requestPending'] );
		self::assertNull( $cards[1]['territoryLocality'] );
		self::assertSame(
			array(
				'type' => 'overseer',
				'name' => 'Brother Smith',
				'since' => '2030-08-03',
				'isYou' => false,
			),
			$cards[1]['holder']
		);
		self::assertTrue( $cards[2]['holder']['isYou'] );
		self::assertSame( 'circuit_overseer', $cards[3]['holder']['type'] );
		self::assertSame( 'Circuit Overseer', $cards[3]['holder']['name'] );
		self::assertTrue( $cards[4]['requestPending'] );
		self::assertSame(
			array( 'house_to_house', 'house_to_house', 'house_to_house', 'house_to_house', 'business' ),
			array_column( $cards, 'territoryType' )
		);

		$query = $wpdb->requestCardQuery;
		self::assertIsArray( $query );
		self::assertStringContainsString( "t.allocation_type = 'service_group'", $query['query'] );
		self::assertStringContainsString( "t.status = 'active' AND t.is_exception = 0", $query['query'] );
		self::assertStringContainsString( 'a.date_completed IS NULL', $query['query'] );
		self::assertStringNotContainsString( 'private_payload', $query['query'] );
		self::assertStringNotContainsString( 'notes', $query['query'] );
		self::assertSame( 7, end( $query['args'] ) );
	}

	public function test_mobile_request_cards_fail_closed_on_two_open_assignments(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$this->authorizeMobileGroupOverseer( $wpdb, 970310 );
		$row = array(
			'territory_id' => 'territory-1',
			'territory_number' => 1,
			'territory_locality' => 'North',
			'group_id' => 7,
			'assignee_type' => 'group',
			'overseer_user_id' => null,
			'overseer_name' => 'Group 7',
			'date_assigned' => '2030-08-03',
			'open_requests' => 0,
		);
		$wpdb->requestCardRows = array( $row, $row );

		$this->expectException( RuntimeException::class );
		Territories::mobile_request_cards();
	}

	public function test_mobile_request_cards_hide_an_unusable_assignment_date(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$this->authorizeMobileGroupOverseer( $wpdb, 970311 );
		$wpdb->requestCardRows = array(
			array(
				'territory_id' => 'territory-1',
				'territory_number' => 1,
				'territory_locality' => 'North',
				'territory_type' => 'house_to_house',
				'group_id' => 7,
				'assignee_type' => 'overseer',
				'overseer_user_id' => 970312,
				'overseer_name' => 'Brother Smith',
				'date_assigned' => '0000-00-00',
				'open_requests' => 0,
			),
		);

		$cards = Territories::mobile_request_cards();

		self::assertSame( 'Brother Smith', $cards[0]['holder']['name'] );
		self::assertNull( $cards[0]['holder']['since'] );
	}

	public function test_mobile_group_overseer_can_complete_own_assignment(): void {
		$today = substr( gmdate( 'Y-m-d H:i:s' ), 0, 10 );
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->completeRow = array(
			'id' => 'assignment-7',
			'group_id' => 7,
			'date_assigned' => '2020-01-01',
		);
		$wpdb->completedRow = array(
			'id' => 'assignment-7',
			'territory_id' => 'territory-7',
			'group_id' => 7,
			'allocation_purpose' => 'field_service',
			'territory_number' => 14,
			'territory_locality' => 'North',
			'territory_type' => 'house_to_house',
			'assignee_type' => 'group',
			'overseer_user_id' => null,
			'overseer_name' => '',
			'service_year' => '2030',
			'date_assigned' => '2020-01-01',
			'date_completed' => $today,
			'created_at' => '2020-01-01 00:00:00',
			'updated_at' => '2020-01-01 00:00:00',
		);
		$this->authorizeMobileGroupOverseer( $wpdb, 970303 );

		$assignment = Territories::mobile_complete_assignment(
			'territory-7',
			array( 'dateCompleted' => $today )
		);

		self::assertSame( 'assignment-7', $assignment['id'] );
		self::assertSame( $today, $assignment['dateCompleted'] );
		$update = end( $wpdb->updates );
		self::assertIsArray( $update );
		self::assertSame( $today, $update['data']['date_completed'] );
		self::assertSame( 'assignment-7', $update['where']['id'] );
	}

	public function test_mobile_complete_rejects_assignments_outside_caller_scope(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->completeRow = null;
		$wpdb->completedRow = null;
		$this->authorizeMobileGroupOverseer( $wpdb, 970304 );

		try {
			Territories::mobile_complete_assignment(
				'territory-foreign',
				array( 'dateCompleted' => '2030-05-01' )
			);
			self::fail( 'An out-of-scope territory completion was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 404, $error->status() );
			self::assertSame( 'not_found', $error->error_code() );
		}
		self::assertSame( array(), $wpdb->updates );
	}

	public function test_mobile_complete_defaults_to_the_congregation_local_date(): void {
		// 01:00 on 1 May in Johannesburg is still 30 April in UTC.
		$GLOBALS['clm_test_timezone'] = 'Africa/Johannesburg';
		$GLOBALS['clm_test_now'] = '2030-05-01 01:00:00';
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->completeRow = array(
			'id' => 'assignment-7',
			'group_id' => 7,
			'date_assigned' => '2030-05-01',
		);
		$wpdb->completedRow = array(
			'id' => 'assignment-7',
			'territory_id' => 'territory-7',
			'group_id' => 7,
			'allocation_purpose' => 'field_service',
			'territory_number' => 14,
			'territory_locality' => 'North',
			'territory_type' => 'house_to_house',
			'assignee_type' => 'group',
			'overseer_user_id' => null,
			'overseer_name' => '',
			'service_year' => '2030',
			'date_assigned' => '2030-05-01',
			'date_completed' => '2030-05-01',
			'created_at' => '2030-05-01 00:00:00',
			'updated_at' => '2030-05-01 00:00:00',
		);
		$this->authorizeMobileGroupOverseer( $wpdb, 970306 );

		Territories::mobile_complete_assignment( 'territory-7', array( 'dateCompleted' => null ) );

		$update = end( $wpdb->updates );
		self::assertIsArray( $update );
		self::assertSame( '2030-05-01', $update['data']['date_completed'] );
	}

	public function test_mobile_complete_rejects_a_future_completion_date(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->completeRow = array(
			'id' => 'assignment-7',
			'group_id' => 7,
			'date_assigned' => '2020-01-01',
		);
		$this->authorizeMobileGroupOverseer( $wpdb, 970305 );

		try {
			Territories::mobile_complete_assignment(
				'territory-7',
				array( 'dateCompleted' => '2999-01-01' )
			);
			self::fail( 'A future territory completion date was accepted.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 422, $error->status() );
			self::assertSame( 'invalid_completion_date', $error->error_code() );
		}
	}

	public function test_mobile_approve_rejects_requests_without_a_specific_card(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->requestRowFull = array(
			'id' => 'request-any',
			'territory_id' => null,
			'group_id' => 7,
			'requested_by' => 970303,
			'note' => 'Any card please',
			'status' => 'open',
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-01 00:00:00',
			'resolved_at' => null,
			'resolved_by' => null,
		);
		$this->authorizeMobileManager( $wpdb, 970401, Capabilities::ROLE_SERVICE_OVERSEER );

		try {
			Territories::mobile_approve_request( 'request-any', array() );
			self::fail( 'An open-ended territory request was approved from mobile.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 422, $error->status() );
			self::assertSame( 'territory_required', $error->error_code() );
		}
	}

	public function test_manager_can_decline_an_open_request(): void {
		$wpdb = new MobileTerritoryRequestWpdb();
		$wpdb->requestRowFull = array(
			'id' => 'request-decline',
			'territory_id' => 'territory-7',
			'group_id' => 7,
			'requested_by' => 970303,
			'note' => null,
			'status' => 'open',
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-01 00:00:00',
			'resolved_at' => null,
			'resolved_by' => null,
		);
		$wpdb->requestRow = array(
			'id' => 'request-decline',
			'territory_id' => 'territory-7',
			'group_id' => 7,
			'requested_by' => 970303,
			'note' => null,
			'status' => 'declined',
			'created_at' => '2030-01-01 00:00:00',
			'updated_at' => '2030-01-01 00:00:00',
			'resolved_at' => '2030-01-02 00:00:00',
			'territory_number' => 14,
			'territory_locality' => 'North',
			'territory_type' => 'letter_writing',
		);
		$this->authorizeMobileManager( $wpdb, 970402, Capabilities::ROLE_SERVICE_OVERSEER );

		$request = Territories::decline_request( 'request-decline' );

		self::assertSame( 'declined', $request['status'] );
		$update = end( $wpdb->updates );
		self::assertIsArray( $update );
		self::assertSame( 'declined', $update['data']['status'] );
		self::assertSame( 'request-decline', $update['where']['id'] );
	}

	public function test_mobile_approve_and_decline_require_territory_management(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Territories.php' );
		self::assertStringContainsString( "function mobile_approve_request( string \$id, array \$input ): array {", $source );
		self::assertStringContainsString( "Security::require_cap( 'clm_manage_territories' );", $source );
	}

	/** @return int Authorized territory-manager user ID. */
	private function authorizeMobileManager( MobileTerritoryRequestWpdb $wpdb, int $userId, string $role ): int {
		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User(
			$userId,
			array( $role ),
			array_fill_keys( Capabilities::role_defaults( $role ), true )
		);
		$GLOBALS['clm_test_current_user_id'] = $userId;
		Access::refresh_user_groups( $userId );
		$this->mobileOverseerTeardown[] = array( $originalWpdb, $originalUsers, $originalUserId );
		return $userId;
	}

	/** @return int Authorized group-overseer user ID. */
	private function authorizeMobileGroupOverseer( MobileTerritoryRequestWpdb $wpdb, int $userId ): int {		$originalWpdb = $GLOBALS['wpdb'];
		$originalUsers = $GLOBALS['clm_test_users'];
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['clm_test_users'][ $userId ] = new WP_User(
			$userId,
			array( Capabilities::ROLE_GROUP_OVERSEER ),
			array_fill_keys( Capabilities::overseer_defaults(), true )
		);
		$GLOBALS['clm_test_current_user_id'] = $userId;
		Access::refresh_user_groups( $userId );
		// The caller restores globals through the shared teardown below.
		$this->mobileOverseerTeardown[] = array( $originalWpdb, $originalUsers, $originalUserId );
		return $userId;
	}

	public function test_assigned_card_detail_requires_a_current_browser_session_and_mandatory_audit(): void {
		$detail = $this->methodSource('assigned_card');
		$shape = $this->methodSource('shape_assigned_card');

		self::assertStringContainsString('Security::require_browser_session()', $detail);
		self::assertStringContainsString("((a.assignee_type = 'overseer' AND a.overseer_user_id = %d) OR a.assignee_type = 'group')", $detail);
		self::assertStringContainsString('a.id assignment_id, a.group_id assignment_group_id, a.allocation_purpose, a.assignee_type, a.service_year', $detail);
		self::assertStringContainsString(
			'SELECT t.id, t.group_id, t.number, t.locality, t.territory_type, t.geometry_encrypted,',
			$detail
		);
		self::assertStringContainsString('t.coordinates, t.highlighted_roads,', $detail);
		self::assertStringNotContainsString('SELECT t.*', $detail);
		self::assertStringNotContainsString('private_payload_encrypted', $detail);
		self::assertStringNotContainsString('exception_reason', $detail);
		self::assertStringNotContainsString('external_id', $detail);
		self::assertStringContainsString("'territory.assigned_card.reveal'", $detail);
		self::assertStringContainsString('Security::require_audit(', $detail);
		$shapePosition = strpos($detail, '$card = self::shape_assigned_card( $row )');
		$auditPosition = strpos($detail, 'Security::require_audit(');
		$returnPosition = strpos($detail, 'return $card;');
		self::assertIsInt($shapePosition);
		self::assertIsInt($auditPosition);
		self::assertIsInt($returnPosition);
		self::assertTrue($shapePosition < $auditPosition && $auditPosition < $returnPosition);
		self::assertStringContainsString('self::geometry_from_row( $r )', $shape);
		self::assertStringContainsString("'assigneeType'", $shape);
		self::assertStringNotContainsString('self::private_from_row', $shape);
		self::assertStringNotContainsString("'notes'", $shape);
		self::assertStringNotContainsString("'exceptionReason'", $shape);
	}

	public function test_default_assignment_history_is_current_service_year_plus_every_open_row(): void {
		$GLOBALS['clm_test_now'] = '2030-07-15 12:00:00';

		$default = $this->invoke('assignment_filters', null, null);
		self::assertSame(array('(a.service_year = %s OR a.date_completed IS NULL)'), $default['where']);
		self::assertSame(array('2030'), $default['args']);

		$year = $this->invoke('assignment_filters', '2031', null);
		self::assertSame(array('a.service_year = %s'), $year['where']);
		self::assertSame(array('2031'), $year['args']);

		$territory = $this->invoke('assignment_filters', null, 'territory-1');
		self::assertSame(array('a.territory_id = %s'), $territory['where']);
		self::assertSame(array('territory-1'), $territory['args']);

		$combined = $this->invoke('assignment_filters', '2031', 'territory-1');
		self::assertSame(array('a.service_year = %s', 'a.territory_id = %s'), $combined['where']);
		self::assertSame(array('2031', 'territory-1'), $combined['args']);
	}

	public function test_overview_uses_bounded_aggregate_and_latest_row_queries(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new TerritoryOverviewWpdb();
		$wpdb->aggregateRows = array(
			array(
				'territory_id' => 'territory-1',
				'total_times_worked' => '12000',
				'last_completed' => '2030-06-30',
				'is_currently_assigned' => '1',
				'covered_this_service_year' => '1',
			),
			array(
				'territory_id' => 'territory-2',
				'total_times_worked' => '4',
				'last_completed' => '2030-05-15',
				'is_currently_assigned' => '0',
				'covered_this_service_year' => '0',
			),
			array(
				'territory_id' => 'territory-campaign-open',
				'total_times_worked' => '0',
				'last_completed' => null,
				'is_currently_assigned' => '1',
				'covered_this_service_year' => '0',
			),
		);
		$wpdb->latestRows = array(
			array('territory_id' => 'territory-1', 'date_assigned' => '2030-07-01', 'overseer_name' => 'Current Overseer'),
			array('territory_id' => 'territory-2', 'date_assigned' => '2030-05-01', 'overseer_name' => 'Previous Overseer'),
			array('territory_id' => 'territory-campaign-open', 'date_assigned' => '2030-07-10', 'overseer_name' => 'Campaign Overseer'),
		);
		$GLOBALS['wpdb'] = $wpdb;

		try {
			$state = $this->invoke('overview_assignment_state', array(7, 9), '2030');
		} finally {
			$GLOBALS['wpdb'] = $original;
		}

		self::assertCount(3, $state);
		self::assertSame(12000, $state['territory-1']['totalTimesWorked']);
		self::assertSame('2030-06-30', $state['territory-1']['lastCompleted']);
		self::assertSame('2030-07-01', $state['territory-1']['lastAssigned']);
		self::assertSame('Current Overseer', $state['territory-1']['lastOverseer']);
		self::assertTrue($state['territory-1']['isCurrentlyAssigned']);
		self::assertTrue($state['territory-1']['coveredThisServiceYear']);
		self::assertFalse($state['territory-2']['isCurrentlyAssigned']);
		self::assertFalse($state['territory-2']['coveredThisServiceYear']);
		self::assertTrue($state['territory-campaign-open']['isCurrentlyAssigned']);
		self::assertSame(0, $state['territory-campaign-open']['totalTimesWorked']);
		self::assertNull($state['territory-campaign-open']['lastCompleted']);
		self::assertSame('2030-07-10', $state['territory-campaign-open']['lastAssigned']);
		self::assertSame('Campaign Overseer', $state['territory-campaign-open']['lastOverseer']);
		self::assertFalse($state['territory-campaign-open']['coveredThisServiceYear']);

		self::assertCount(2, $wpdb->queries);
		self::assertStringContainsString("COUNT(CASE WHEN a.allocation_purpose = 'field_service' THEN a.date_completed END)", $wpdb->queries[0]['query']);
		self::assertStringContainsString("MAX(CASE WHEN a.allocation_purpose = 'field_service' THEN a.date_completed END)", $wpdb->queries[0]['query']);
		self::assertStringContainsString('MAX(CASE WHEN a.date_completed IS NULL THEN 1 ELSE 0 END)', $wpdb->queries[0]['query']);
		self::assertStringNotContainsString("AND a.allocation_purpose = 'field_service' AND t.status", $wpdb->queries[0]['query']);
		self::assertStringContainsString('GROUP BY a.territory_id', $wpdb->queries[0]['query']);
		self::assertStringContainsString('LIMIT 5001', $wpdb->queries[0]['query']);
		self::assertSame('2030', $wpdb->queries[0]['args'][0]);
		self::assertStringNotContainsString('LEFT JOIN %i newer', $wpdb->queries[1]['query']);
		self::assertStringNotContainsString('newer.id IS NULL', $wpdb->queries[1]['query']);
		self::assertStringContainsString('INNER JOIN %i a ON a.id = (SELECT latest.id FROM %i latest WHERE latest.territory_id = t.id ORDER BY latest.territory_id DESC, latest.date_assigned DESC, latest.id DESC LIMIT 1)', $wpdb->queries[1]['query']);
		self::assertStringNotContainsString('latest.allocation_purpose', $wpdb->queries[1]['query']);
		self::assertStringNotContainsString('a.allocation_purpose', $wpdb->queries[1]['query']);
		self::assertStringContainsString('LIMIT 5001', $wpdb->queries[1]['query']);
		self::assertSame(
			array('wp_clm_territories', 'wp_clm_territory_assignments', 'wp_clm_territory_assignments', 'wp_users', 7, 9),
			$wpdb->queries[1]['args']
		);
		self::assertStringNotContainsString('self::assignments()', $this->methodSource('overview'));
		$overviewSource = $this->methodSource('overview');
		self::assertStringContainsString('public static function overview( bool $include_recently_completed = false )', $overviewSource);
		self::assertStringContainsString("\$tracks_coverage = 'service_group' === \$territory['allocationType'] && 'field_service' === \$territory['allocationPurpose']", $overviewSource);
		self::assertStringContainsString("null === \$last_completed ? 'never-worked'", $overviewSource);
		self::assertStringContainsString("static fn( array \$s ): bool => \$s['isCurrentlyAssigned']", $overviewSource);
		self::assertStringContainsString("'coverageEligible'    => \$tracks_coverage", $overviewSource);
		self::assertStringContainsString(": 'not-tracked'", $overviewSource);
		self::assertStringContainsString("'coverageEligible'       => \$coverage_eligible", $overviewSource);
		self::assertStringContainsString('count( $covered ) * 100 / $coverage_eligible', $overviewSource);
		self::assertStringContainsString('if ( $include_recently_completed )', $overviewSource);
		self::assertStringContainsString("\$overview['recentlyCompleted'] = self::overview_recent_completions( \$groups )", $overviewSource);
	}

	public function test_overview_recent_completions_are_bounded_and_independent_of_service_year(): void {
		$original = $GLOBALS['wpdb'];
		$wpdb = new TerritoryOverviewWpdb();
		$wpdb->recentRows = array(
			array(
				'id' => 'assignment-recent',
				'territory_id' => 'territory-14',
				'group_id' => 7,
				'territory_number' => '14',
				'territory_locality' => 'North',
				'territory_type' => 'house_to_house',
				'overseer_user_id' => '88',
				'overseer_name' => 'Recent Overseer',
				'service_year' => '2029',
				'date_assigned' => '2029-08-01',
				'date_completed' => '2029-08-30',
				'created_at' => '2029-08-01 10:00:00',
				'updated_at' => '2029-08-30 10:00:00',
			),
		);
		$GLOBALS['wpdb'] = $wpdb;

		try {
			$rows = $this->invoke('overview_recent_completions', array(7, 9));
		} finally {
			$GLOBALS['wpdb'] = $original;
		}

		self::assertCount(1, $rows);
		self::assertSame('assignment-recent', $rows[0]['id']);
		self::assertSame(14, $rows[0]['territoryNumber']);
		self::assertSame('2029-08-30', $rows[0]['dateCompleted']);
		self::assertCount(1, $wpdb->queries);
		self::assertStringContainsString('a.date_completed IS NOT NULL', $wpdb->queries[0]['query']);
		self::assertStringContainsString("t.status = 'active'", $wpdb->queries[0]['query']);
		self::assertStringContainsString('t.is_exception = 0', $wpdb->queries[0]['query']);
		self::assertStringContainsString('ORDER BY a.date_completed DESC, a.date_assigned DESC, a.id DESC LIMIT 6', $wpdb->queries[0]['query']);
		self::assertSame(array(7, 9), array_slice($wpdb->queries[0]['args'], -2));
	}

	public function test_only_active_non_exception_territories_can_open_assignments(): void {
		$this->invoke('assert_assignable_territory', array('status' => 'active', 'is_exception' => 0));
		$this->addToAssertionCount(1);

		foreach (
			array(
				array(array('status' => 'retired', 'is_exception' => 0), 'territory_inactive'),
				array(array('status' => 'active', 'is_exception' => 1), 'territory_exception'),
			) as $case
		) {
			$territory = $case[0];
			$code = $case[1];
			try {
				$this->invoke('assert_assignable_territory', $territory);
				self::fail('Expected a hidden territory to be unavailable for assignment.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame($code, $error->error_code());
			}
		}
	}

	public function test_reopening_an_assignment_rechecks_visibility_under_the_territory_lock(): void {
		$context = $this->methodSource('locked_assignment_context');
		$update = $this->methodSource('update_assignment');

		self::assertStringContainsString('SELECT id, group_id, allocation_type, allocation_group_id, allocation_purpose, status, is_exception FROM %i WHERE id = %s FOR UPDATE', $context);
		$lock = strpos($update, 'locked_assignment_context');
		$allocation = strpos($update, 'assert_assignment_matches_current_allocation( $territory, $group_id, self::stored_allocation_purpose( $locked ) )');
		$guard = strpos($update, 'assert_assignable_territory( $territory )');
		$slot = strpos($update, 'assert_reopen_slot_available');
		self::assertNotFalse($lock);
		self::assertNotFalse($allocation);
		self::assertNotFalse($guard);
		self::assertNotFalse($slot);
		self::assertGreaterThan($lock, $allocation);
		self::assertGreaterThan($allocation, $guard);
		self::assertGreaterThan($guard, $slot);
	}

	public function test_territory_cannot_be_hidden_while_an_assignment_is_open(): void {
		$original = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public string $query = '';
			public bool $fail = false;

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			public function get_var(string $query): string {
				$this->query = $query;
				if ($this->fail) {
					$this->last_error = 'simulated read failure';
					return '';
				}
				return 'open-assignment';
			}
		};

		try {
			foreach (array(array('status' => 'retired'), array('status' => 'transferred'), array('isException' => true)) as $input) {
				try {
					$this->invoke(
						'assert_no_open_assignment_when_hiding',
						array('status' => 'active', 'is_exception' => 0),
						$input,
						'territory-1'
					);
					self::fail('Expected an open territory assignment to prevent hiding.');
				} catch (Domain_Error $error) {
					self::assertSame(409, $error->status());
					self::assertSame('territory_open_assignment', $error->error_code());
				}
			}
			self::assertStringContainsString('date_completed IS NULL', $GLOBALS['wpdb']->query);
			self::assertStringContainsString('FOR UPDATE', $GLOBALS['wpdb']->query);

			$GLOBALS['wpdb']->fail = true;
			try {
				$this->invoke(
					'assert_no_open_assignment_when_hiding',
					array('status' => 'active', 'is_exception' => 0),
					array('status' => 'retired'),
					'territory-1'
				);
				self::fail('Expected a failed assignment read to abort the update.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('open territory assignment check could not be completed', $error->getMessage());
			}
		} finally {
			$GLOBALS['wpdb'] = $original;
		}

		$source = $this->methodSource('update');
		$rowLock = strpos($source, 'SELECT * FROM %i WHERE id = %s FOR UPDATE');
		$visibilityGuard = strpos($source, 'assert_no_open_assignment_when_hiding');
		self::assertNotFalse($rowLock);
		self::assertNotFalse($visibilityGuard);
		self::assertGreaterThan($rowLock, $visibilityGuard, 'The visibility guard must run after the territory row lock.');
	}

	public function test_open_assignment_blocks_real_allocation_changes_but_not_no_op_submissions(): void {
		$original = $GLOBALS['wpdb'];
		$db = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public bool $hasOpenAssignment = true;
			public int $reads = 0;
			public string $query = '';

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				$this->query = $query;
				return $query;
			}

			public function get_var(string $query): ?string {
				$this->query = $query;
				++$this->reads;
				return $this->hasOpenAssignment ? 'assignment-open' : null;
			}
		};
		$GLOBALS['wpdb'] = $db;
		$current = array(
			'allocation_type' => 'service_group',
			'allocation_group_id' => 1,
			'allocation_purpose' => 'field_service',
		);

		try {
			$this->invoke(
				'assert_no_open_assignment_when_allocation_changes',
				$current,
				array('type' => 'service_group', 'groupId' => 1, 'purpose' => 'field_service'),
				true,
				'territory-1'
			);
			self::assertSame(0, $db->reads, 'A canonical no-op must not be treated as assignment history.');

			try {
				$this->invoke(
					'assert_no_open_assignment_when_allocation_changes',
					$current,
					array('type' => 'service_group', 'groupId' => 2, 'purpose' => 'field_service'),
					true,
					'territory-1'
				);
				self::fail('An open assignment did not block a responsibility change.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('territory_open_assignment', $error->error_code());
			}
			self::assertSame(1, $db->reads);
			self::assertStringContainsString('date_completed IS NULL', $db->query);

			$db->hasOpenAssignment = false;
			$this->invoke(
				'assert_no_open_assignment_when_allocation_changes',
				$current,
				array('type' => 'circuit_overseer', 'groupId' => null, 'purpose' => 'memorial_campaign'),
				true,
				'territory-1'
			);
			self::assertSame(2, $db->reads, 'Completed history must not block reallocation.');
		} finally {
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_overview_clock_uses_the_wordpress_site_date_and_service_year(): void {
		$GLOBALS['clm_test_timezone'] = 'Pacific/Auckland';
		$GLOBALS['clm_test_now'] = '2030-09-01 00:15:00';

		$clock = $this->invoke('overview_clock');

		self::assertSame('Pacific/Auckland', $clock['now']->getTimezone()->getName());
		self::assertSame('2030-09-01', $clock['today']);
		self::assertSame('2031', $clock['serviceYear']);
		self::assertStringContainsString("'today'       => \$today", $this->methodSource('overview'));
	}

	public function test_overview_clock_uses_the_configured_service_year_start_month(): void {
		$GLOBALS['clm_test_congregation_profile'] = array('territoryServiceYearStartMonth' => 4);
		$GLOBALS['clm_test_now'] = '2030-03-31 23:59:00';
		self::assertSame('2030', $this->invoke('overview_clock')['serviceYear']);

		$GLOBALS['clm_test_now'] = '2030-04-01 00:00:00';
		self::assertSame('2031', $this->invoke('overview_clock')['serviceYear']);

		$GLOBALS['clm_test_congregation_profile'] = array('territoryServiceYearStartMonth' => 1);
		self::assertSame('2030', $this->invoke('overview_clock')['serviceYear']);
	}

	private function invoke(string $method, mixed ...$args): mixed {
		return (new ReflectionMethod(Territories::class, $method))->invoke(null, ...$args);
	}

	private function methodSource(string $method): string {
		$reflection = new ReflectionMethod(Territories::class, $method);
		$lines = file($reflection->getFileName());
		self::assertIsArray($lines);
		return implode(
			'',
			array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)
		);
	}
}
