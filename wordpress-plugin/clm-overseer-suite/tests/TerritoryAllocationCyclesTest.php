<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Territory_Allocation_Cycles;
use PHPUnit\Framework\TestCase;

/** Stateful database double for one recurring congregation-wide allocation. */
final class TerritoryAllocationCyclesWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var array<string,mixed> */
	public array $territory = array(
		'id' => 'territory-5',
		'group_id' => null,
		'allocation_type' => 'midweek_group',
		'allocation_group_id' => null,
		'allocation_purpose' => 'convention_campaign',
		'allocation_assigned_date' => '2031-08-05',
		'allocation_estimated_completion_date' => '2031-08-19',
		'number' => 5,
		'locality' => 'Ardley North',
		'territory_type' => 'house_to_house',
		'status' => 'active',
		'is_exception' => 0,
	);
	/** @var array<string,mixed> */
	public array $currentCycle = array(
		'id' => 'cycle-2030',
		'territory_id' => 'territory-5',
		'group_id' => null,
		'allocation_type' => 'midweek_group',
		'allocation_purpose' => 'convention_campaign',
		'assigned_date' => '2030-08-05',
		'estimated_completion_date' => '2030-08-19',
		'status' => 'completed',
		'date_completed' => '2030-08-17',
		'current_slot' => 1,
		'source_revision' => null,
		'progress_payload_encrypted' => null,
		'road_count' => 0,
		'worked_road_count' => 0,
		'partial_road_count' => 0,
		'row_version' => 4,
		'completed_by' => 940001,
		'territory_type' => 'house_to_house',
		'created_at' => '2030-08-05 09:00:00',
		'updated_at' => '2030-08-17 16:00:00',
	);
	/** @var list<array<string,mixed>> */
	public array $insertedCycles = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var list<int> */
	public array $userGroups = array(1);
	/** @var list<int> */
	public array $activeGroups = array(1);
	/** @var list<array<string,mixed>> */
	public array $currentSummaryRows = array();
	/** @var list<array<string,mixed>> */
	public array $historySummaryRows = array();
	/** @var array<string,mixed>|null */
	public ?array $mapCard = null;
	/** Group applied when the territory row is locked, simulating a concurrent move. */
	public ?int $territoryGroupOnLock = null;
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $queryLog = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	public function prepare(string $query, mixed ...$args): string {
		$token = 'allocation_cycle_query_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		$this->queryLog[] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<int> */
	public function get_col(string $token): array {
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		return str_contains($prepared['query'], 'SELECT og.group_id') ? $this->userGroups : $this->activeGroups;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $token, string $output = ARRAY_A): ?array {
		unset($output);
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		if (str_contains($prepared['query'], 'SELECT COUNT(*) cycle_count')) {
			$all = array_merge($this->currentSummaryRows, $this->historySummaryRows);
			return array(
				'cycle_count' => count($all),
				'current_count' => count($this->currentSummaryRows),
				'history_count' => count($this->historySummaryRows),
				'in_progress_count' => count(array_filter($all, static fn(array $row): bool => 'in_progress' === $row['status'])),
				'completed_count' => count(array_filter($all, static fn(array $row): bool => 'completed' === $row['status'])),
				'cancelled_count' => count(array_filter($all, static fn(array $row): bool => 'cancelled' === $row['status'])),
				'road_count' => array_sum(array_column($all, 'road_count')),
				'worked_road_count' => array_sum(array_column($all, 'worked_road_count')),
				'partial_road_count' => array_sum(array_column($all, 'partial_road_count')),
			);
		}
		$table = (string) ($prepared['args'][0] ?? '');
		if (str_contains($table, 'territory_allocation_cycles')) {
			if (str_contains($prepared['query'], 'WHERE c.id = %s')) {
				return $this->currentCycle;
			}
			return 1 === ($this->currentCycle['current_slot'] ?? null) ? $this->currentCycle : null;
		}
		if (str_contains($table, 'territory_map_cards')) {
			return $this->mapCard;
		}
		if (str_contains($table, 'territories')) {
			if (str_contains($prepared['query'], 'FOR UPDATE') && null !== $this->territoryGroupOnLock) {
				$this->territory['group_id'] = $this->territoryGroupOnLock;
				$this->territoryGroupOnLock = null;
			}
			return $this->territory;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $token, string $output = ARRAY_A): array {
		unset($output);
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		$rows = str_contains($prepared['query'], 'c.current_slot IS NULL')
			? $this->historySummaryRows
			: $this->currentSummaryRows;
		$limit = (int) ($prepared['args'][count($prepared['args']) - 2] ?? count($rows));
		$offset = (int) ($prepared['args'][count($prepared['args']) - 1] ?? 0);
		return array_slice($rows, $offset, $limit);
	}

	public function query(string $token): int|false {
		$prepared = $this->prepared[$token] ?? null;
		if (is_array($prepared) && str_contains($prepared['query'], 'partial_road_count = %d')) {
			if (
				'in_progress' !== $this->currentCycle['status']
				|| 1 !== $this->currentCycle['current_slot']
				|| (int) $prepared['args'][10] !== (int) $this->currentCycle['row_version']
			) {
				return 0;
			}
			$this->currentCycle['source_revision'] = (string) $prepared['args'][1];
			$this->currentCycle['progress_payload_encrypted'] = (string) $prepared['args'][2];
			$this->currentCycle['road_count'] = (int) $prepared['args'][3];
			$this->currentCycle['worked_road_count'] = (int) $prepared['args'][4];
			$this->currentCycle['partial_road_count'] = (int) $prepared['args'][5];
			$this->currentCycle['key_id'] = (string) $prepared['args'][6];
			$this->currentCycle['updated_by'] = (int) $prepared['args'][7];
			$this->currentCycle['updated_at'] = (string) $prepared['args'][8];
			$this->currentCycle['row_version'] = (int) $this->currentCycle['row_version'] + 1;
			return 1;
		}
		if (is_array($prepared) && str_contains($prepared['query'], 'UPDATE %i SET status = %s,current_slot = NULL')) {
			$this->currentCycle['status'] = (string) $prepared['args'][1];
			$this->currentCycle['current_slot'] = null;
			$this->currentCycle['row_version'] = (int) $this->currentCycle['row_version'] + 1;
			return 1;
		}
		if (is_array($prepared) && str_contains($prepared['query'], 'UPDATE %i SET date_completed = %s,row_version')) {
			if (
				'completed' !== $this->currentCycle['status']
				|| 1 !== $this->currentCycle['current_slot']
				|| (int) $prepared['args'][5] !== (int) $this->currentCycle['row_version']
			) {
				return 0;
			}
			$this->currentCycle['date_completed'] = (string) $prepared['args'][1];
			$this->currentCycle['updated_by'] = (int) $prepared['args'][2];
			$this->currentCycle['updated_at'] = (string) $prepared['args'][3];
			$this->currentCycle['row_version'] = (int) $this->currentCycle['row_version'] + 1;
			return 1;
		}
		if (is_array($prepared) && str_contains($prepared['query'], 'UPDATE %i SET status = %s,date_completed = %s')) {
			if (
				'in_progress' !== $this->currentCycle['status']
				|| 1 !== $this->currentCycle['current_slot']
				|| (int) $prepared['args'][7] !== (int) $this->currentCycle['row_version']
			) {
				return 0;
			}
			$this->currentCycle['status'] = 'completed';
			$this->currentCycle['date_completed'] = (string) $prepared['args'][2];
			$this->currentCycle['completed_by'] = (int) $prepared['args'][3];
			$this->currentCycle['updated_by'] = (int) $prepared['args'][4];
			$this->currentCycle['updated_at'] = (string) $prepared['args'][5];
			$this->currentCycle['row_version'] = (int) $this->currentCycle['row_version'] + 1;
			return 1;
		}
		return 1;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		if (str_contains($table, 'territory_allocation_cycles')) {
			$this->insertedCycles[] = $data;
		} elseif (str_contains($table, 'audit_log')) {
			$this->auditRows[] = $data;
		}
		++$this->insert_id;
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($formats, $whereFormats);
		if (!str_contains($table, 'territory_allocation_cycles')) {
			return 1;
		}
		foreach ($where as $field => $value) {
			if (($this->currentCycle[$field] ?? null) !== $value) {
				return 0;
			}
		}
		$this->currentCycle = array_replace($this->currentCycle, $data);
		return 1;
	}
}

final class TerritoryAllocationCyclesTest extends TestCase {
	private mixed $originalWpdb;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	private int $originalUserId;
	private string $originalSessionToken;
	private TerritoryAllocationCyclesWpdb $db;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		$this->originalUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalSessionToken = (string) $GLOBALS['clm_test_session_token'];
		$this->db = new TerritoryAllocationCyclesWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['clm_test_current_user_id'] = 950038;
		$GLOBALS['clm_test_session_token'] = 'allocation-cycle-browser-session';
		$GLOBALS['clm_test_users'][950038] = new WP_User(
			950038,
			array(Capabilities::ROLE_COORDINATOR),
			array_fill_keys(Capabilities::coordinator_defaults(), true)
		);
		Access::refresh_user_groups(950038);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_current_user_id'] = $this->originalUserId;
		$GLOBALS['clm_test_session_token'] = $this->originalSessionToken;
		parent::tearDown();
	}

	public function test_recurring_same_identity_archives_completed_history_and_starts_fresh_cycle(): void {
		Db::transaction(
			function (): void {
				Territory_Allocation_Cycles::synchronize_locked($this->db->territory);
			}
		);

		self::assertSame('completed', $this->db->currentCycle['status']);
		self::assertSame('2030-08-17', $this->db->currentCycle['date_completed']);
		self::assertNull($this->db->currentCycle['current_slot']);
		self::assertSame(5, $this->db->currentCycle['row_version']);
		self::assertCount(1, $this->db->insertedCycles);
		$successor = $this->db->insertedCycles[0];
		self::assertSame('in_progress', $successor['status']);
		self::assertSame('2031-08-05', $successor['assigned_date']);
		self::assertSame('2031-08-19', $successor['estimated_completion_date']);
		self::assertNull($successor['date_completed']);
		self::assertSame(1, $successor['current_slot']);
		self::assertSame(0, $successor['partial_road_count']);
		self::assertNotSame('cycle-2030', $successor['id']);
	}

	public function test_completion_requires_an_open_cycle_and_non_regressing_date(): void {
		$this->invoke('assert_cycle_completable', array('status' => 'in_progress', 'assigned_date' => '2030-08-05'), '2030-08-05');
		$this->invoke(
			'assert_cycle_completable',
			array('status' => 'completed', 'assigned_date' => '2030-08-05', 'date_completed' => '2030-08-06'),
			'2030-08-07'
		);
		self::addToAssertionCount(1);

		foreach (
			array(
				array(array('status' => 'cancelled', 'assigned_date' => '2030-08-05', 'date_completed' => null), '2030-08-06', 'allocation_cycle_not_open'),
				array(array('status' => 'in_progress', 'assigned_date' => '2030-08-05'), '2030-08-04', 'invalid_request'),
			) as [$cycle, $date, $code]
		) {
			try {
				$this->invoke('assert_cycle_completable', $cycle, $date);
				self::fail('An invalid completion transition was accepted.');
			} catch (Domain_Error $error) {
				self::assertSame($code, $error->error_code());
			}
		}
	}

	public function test_complete_atomically_corrects_date_and_preserves_original_completer(): void {
		$result = Territory_Allocation_Cycles::complete(
			'cycle-2030',
			array('expectedVersion' => 4, 'dateCompleted' => '2030-08-18', 'confirmIncomplete' => false, 'sourceRevision' => null)
		);

		self::assertSame('completed', $result['status']);
		self::assertSame('2030-08-18', $result['dateCompleted']);
		self::assertSame(5, $result['rowVersion']);
		self::assertSame(940001, $this->db->currentCycle['completed_by']);
		self::assertSame(950038, $this->db->currentCycle['updated_by']);
		self::assertContains(
			'territory.allocation_cycle.completion_date_correct',
			array_column($this->db->auditRows, 'action_name')
		);
	}

	public function test_complete_retains_in_progress_to_completed_semantics(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;

		$result = Territory_Allocation_Cycles::complete(
			'cycle-2030',
			array('expectedVersion' => 4, 'dateCompleted' => '2030-08-17', 'confirmIncomplete' => false, 'sourceRevision' => null)
		);

		self::assertSame('completed', $result['status']);
		self::assertSame('2030-08-17', $result['dateCompleted']);
		self::assertSame(950038, $this->db->currentCycle['completed_by']);
		self::assertContains('territory.allocation_cycle.complete', array_column($this->db->auditRows, 'action_name'));
	}

	public function test_completion_date_correction_rejects_regression_stale_version_and_closed_status(): void {
		try {
			Territory_Allocation_Cycles::complete(
				'cycle-2030',
				array('expectedVersion' => 4, 'dateCompleted' => '2030-08-04', 'confirmIncomplete' => false, 'sourceRevision' => null)
			);
			self::fail('A completion date before assignment was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_request', $error->error_code());
		}
		self::assertSame('2030-08-17', $this->db->currentCycle['date_completed']);

		try {
			Territory_Allocation_Cycles::complete(
				'cycle-2030',
				array('expectedVersion' => 3, 'dateCompleted' => '2030-08-18', 'confirmIncomplete' => false, 'sourceRevision' => null)
			);
			self::fail('A stale completion-date correction was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('allocation_cycle_changed', $error->error_code());
		}

		$this->db->currentCycle['status'] = 'cancelled';
		$this->db->currentCycle['date_completed'] = null;
		try {
			Territory_Allocation_Cycles::complete(
				'cycle-2030',
				array('expectedVersion' => 4, 'dateCompleted' => '2030-08-18', 'confirmIncomplete' => false, 'sourceRevision' => null)
			);
			self::fail('A cancelled cycle accepted a completion date.');
		} catch (Domain_Error $error) {
			self::assertSame('allocation_cycle_not_open', $error->error_code());
		}
	}

	public function test_mutation_rejects_a_territory_group_change_before_locking_the_cycle(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->db->territoryGroupOnLock = 2;

		try {
			Territory_Allocation_Cycles::complete(
				'cycle-2030',
				array('expectedVersion' => 4, 'dateCompleted' => '2030-08-17', 'confirmIncomplete' => false, 'sourceRevision' => null)
			);
			self::fail('A territory group change between preflight and row locking was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('territory_group_changed', $error->error_code());
		}

		self::assertSame('in_progress', $this->db->currentCycle['status']);
		self::assertSame(4, $this->db->currentCycle['row_version']);
		self::assertFalse(
			(bool) array_filter(
				$this->db->queryLog,
				static fn(array $entry): bool => str_contains($entry['query'], 'WHERE c.id = %s')
					&& str_contains($entry['query'], 'FOR UPDATE')
			),
			'The cycle must not be locked after the territory leaves the preflight group scope.'
		);
	}

	public function test_unbound_in_progress_detail_uses_live_card_roads_for_effective_progress(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCard('Ridge Road');

		$result = Territory_Allocation_Cycles::detail('cycle-2030');

		self::assertSame(1, $result['roadCount']);
		self::assertSame(0, $result['workedRoadCount']);
		self::assertSame(0, $result['partialRoadCount']);
		self::assertSame(array(), $result['partialRoadIds']);
		self::assertSame(0, $result['progressPercent']);
		self::assertTrue($result['hasMapCard']);
		self::assertFalse($result['sourceBound']);
		self::assertSame('Ridge Road', $result['source']['roads'][0]['name']);
	}

	public function test_completion_binds_the_live_source_requires_incomplete_confirmation_and_stays_immutable(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCard('Ridge Road');
		$shown = Territory_Allocation_Cycles::detail('cycle-2030');
		$this->installMapCard('Same Count, Different Geometry');
		try {
			Territory_Allocation_Cycles::complete(
				'cycle-2030',
				array('expectedVersion' => 4, 'dateCompleted' => '2030-08-17', 'confirmIncomplete' => true, 'sourceRevision' => $shown['sourceRevision'])
			);
			self::fail('A source that changed after the completion dialog opened was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('progress_source_changed', $error->error_code());
		}
		self::assertSame('in_progress', $this->db->currentCycle['status']);
		$this->installMapCard('Ridge Road');

		try {
			Territory_Allocation_Cycles::complete(
				'cycle-2030',
				array('expectedVersion' => 4, 'dateCompleted' => '2030-08-17', 'confirmIncomplete' => false, 'sourceRevision' => $shown['sourceRevision'])
			);
			self::fail('An incomplete live-card allocation was completed without confirmation.');
		} catch (Domain_Error $error) {
			self::assertSame('incomplete_progress_confirmation_required', $error->error_code());
		}
		self::assertSame('in_progress', $this->db->currentCycle['status']);
		self::assertNull($this->db->currentCycle['source_revision']);

		$completed = Territory_Allocation_Cycles::complete(
			'cycle-2030',
			array('expectedVersion' => 4, 'dateCompleted' => '2030-08-17', 'confirmIncomplete' => true, 'sourceRevision' => $shown['sourceRevision'])
		);
		$source = $completed['source'];
		self::assertSame('completed', $completed['status']);
		self::assertTrue($completed['sourceBound']);
		self::assertSame(1, $completed['roadCount']);
		self::assertSame('Ridge Road', $source['roads'][0]['name']);

		$this->installMapCard('A Later Road');
		$terminal = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertSame($source, $terminal['source']);
		self::assertNull($terminal['sourceChanged']);
		self::assertFalse($terminal['hasMapCard']);

		$this->db->currentCycle['current_slot'] = null;
		$history = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertSame($source, $history['source']);
		self::assertSame('Ridge Road', $history['source']['roads'][0]['name']);
	}

	public function test_completion_without_a_card_preserves_explicit_null_when_a_card_appears_later(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;

		$completed = Territory_Allocation_Cycles::complete(
			'cycle-2030',
			array('expectedVersion' => 4, 'dateCompleted' => '2030-08-17', 'confirmIncomplete' => false, 'sourceRevision' => null)
		);
		self::assertNull($completed['source']);
		self::assertSame(0, $completed['roadCount']);

		$this->installMapCard('Road Added Later');
		$later = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertNull($later['source']);
		self::assertSame(0, $later['roadCount']);
		self::assertFalse($later['hasMapCard']);
	}

	public function test_archive_binds_the_live_source_and_history_never_follows_later_card_edits(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCard('Archived Ridge Road');

		$territory = array_replace($this->db->territory, array('allocation_type' => 'unassigned'));
		$token = Db::transaction(
			static fn(): ?array => Territory_Allocation_Cycles::synchronize_locked($territory)
		);
		self::assertNull($token);
		self::assertSame('cancelled', $this->db->currentCycle['status']);
		self::assertNull($this->db->currentCycle['current_slot']);

		$archived = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertSame('Archived Ridge Road', $archived['source']['roads'][0]['name']);
		$source = $archived['source'];

		$this->installMapCard('Replacement Road');
		$history = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertSame($source, $history['source']);
		self::assertSame('Archived Ridge Road', $history['source']['roads'][0]['name']);
		self::assertFalse($history['hasMapCard']);
	}

	public function test_worked_road_ids_reject_duplicates_and_unknown_source_roads(): void {
		$id = 'road_' . str_repeat('a', 40);
		try {
			$this->invoke('requested_road_ids', array($id, $id));
			self::fail('Duplicate worked-road identifiers were accepted.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('duplicates', $error->getMessage());
		}

		try {
			$this->invoke(
				'canonical_worked_ids',
				array($id),
				array('roads' => array(array('id' => 'road_' . str_repeat('b', 40))))
			);
			self::fail('A road outside the immutable source was accepted.');
		} catch (Domain_Error $error) {
			self::assertStringContainsString('outside the saved map source', $error->getMessage());
		}
	}

	public function test_progress_update_requires_an_available_matching_source(): void {
		try {
			$this->invoke('matching_progress_source', null, null);
			self::fail('An empty progress source was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('progress_map_required', $error->error_code());
		}

		$source = array('revision' => str_repeat('a', 64), 'roads' => array());
		try {
			$this->invoke('matching_progress_source', $source, str_repeat('b', 64));
			self::fail('A stale source revision was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('progress_source_changed', $error->error_code());
		}
		self::assertSame($source, $this->invoke('matching_progress_source', $source, str_repeat('a', 64)));
	}

	public function test_progress_update_persists_partial_roads_and_protects_them_from_old_clients(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCard('Ridge Road');
		$shown = Territory_Allocation_Cycles::detail('cycle-2030');
		$roadId = $shown['source']['roads'][0]['id'];

		$partial = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 4,
				'sourceRevision' => $shown['sourceRevision'],
				'workedRoadIds' => array(),
				'partialRoadIds' => array($roadId),
			)
		);

		self::assertSame(array(), $partial['workedRoadIds']);
		self::assertSame(array($roadId), $partial['partialRoadIds']);
		self::assertSame(1, $partial['partialRoadCount']);
		self::assertSame(0, $partial['progressPercent']);
		self::assertSame(5, $partial['rowVersion']);

		try {
			Territory_Allocation_Cycles::update_progress(
				'cycle-2030',
				array(
					'expectedVersion' => 5,
					'sourceRevision' => $shown['sourceRevision'],
					'workedRoadIds' => array($roadId),
				)
			);
			self::fail('An old progress client erased a partially worked road.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('progress_client_outdated', $error->error_code());
		}

		try {
			Territory_Allocation_Cycles::update_progress(
				'cycle-2030',
				array(
					'expectedVersion' => 5,
					'sourceRevision' => $shown['sourceRevision'],
					'workedRoadIds' => array($roadId),
					'partialRoadIds' => array($roadId),
				)
			);
			self::fail('One road was accepted in both progress states.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_request', $error->error_code());
		}

		$worked = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 5,
				'sourceRevision' => $shown['sourceRevision'],
				'workedRoadIds' => array($roadId),
				'partialRoadIds' => array(),
			)
		);
		self::assertSame(array($roadId), $worked['workedRoadIds']);
		self::assertSame(array(), $worked['partialRoadIds']);
		self::assertSame(100, $worked['progressPercent']);
	}

	public function test_source_refresh_preserves_matching_progress_and_adds_new_roads_unworked(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCardRoads(array('Alpha Road', 'Old Unworked Road'));
		$initial = Territory_Allocation_Cycles::detail('cycle-2030');
		$alphaId = $initial['source']['roads'][0]['id'];

		$saved = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 4,
				'sourceRevision' => $initial['sourceRevision'],
				'workedRoadIds' => array($alphaId),
				'partialRoadIds' => array(),
			)
		);
		$this->installMapCardRoads(array('Alpha Road', 'New Road'));
		$stale = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertTrue($stale['sourceChanged']);
		self::assertSame(
			array(
				'targetSourceRevision' => $stale['sourceRefresh']['targetSourceRevision'],
				'currentRoadCount' => 2,
				'latestRoadCount' => 2,
				'unchangedRoadCount' => 1,
				'addedRoadCount' => 1,
				'removedRoadCount' => 1,
				'workedRetainedCount' => 1,
				'workedRemovedCount' => 0,
				'workedRemovedRoadIds' => array(),
				'partialRetainedCount' => 0,
				'partialRemovedCount' => 0,
				'partialRemovedRoadIds' => array(),
			),
			$stale['sourceRefresh']
		);

		$refreshed = Territory_Allocation_Cycles::refresh_source(
			'cycle-2030',
			array(
				'expectedVersion' => $saved['rowVersion'],
				'sourceRevision' => $stale['sourceRevision'],
				'targetSourceRevision' => $stale['sourceRefresh']['targetSourceRevision'],
			)
		);
		self::assertFalse($refreshed['sourceChanged']);
		self::assertNull($refreshed['sourceRefresh']);
		self::assertSame(array('Alpha Road', 'New Road'), array_column($refreshed['source']['roads'], 'name'));
		self::assertSame(array($alphaId), $refreshed['workedRoadIds']);
		self::assertSame(1, $refreshed['workedRoadCount']);
		self::assertSame(0, $refreshed['partialRoadCount']);
		self::assertSame(50, $refreshed['progressPercent']);
		self::assertSame(6, $refreshed['rowVersion']);

		$refreshAudits = array_values(array_filter(
			$this->db->auditRows,
			static fn(array $row): bool => 'territory.progress.source_refresh' === ($row['action_name'] ?? '')
		));
		self::assertCount(1, $refreshAudits);
		$metadata = json_decode((string) $refreshAudits[0]['metadata'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(1, $metadata['added_road_count']);
		self::assertSame(1, $metadata['removed_road_count']);
		self::assertSame(1, $metadata['worked_road_count']);
		self::assertArrayNotHasKey('source_revision', $metadata);
	}

	public function test_source_refresh_fails_closed_before_discarding_marked_roads(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCardRoads(array('Alpha Road', 'Worked Old Road', 'Partial Old Road'));
		$initial = Territory_Allocation_Cycles::detail('cycle-2030');
		$workedId = $initial['source']['roads'][1]['id'];
		$partialId = $initial['source']['roads'][2]['id'];
		$saved = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 4,
				'sourceRevision' => $initial['sourceRevision'],
				'workedRoadIds' => array($workedId),
				'partialRoadIds' => array($partialId),
			)
		);
		$this->installMapCardRoads(array('Alpha Road', 'Replacement Road'));
		$stale = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertSame(1, $stale['sourceRefresh']['workedRemovedCount']);
		self::assertSame(array($workedId), $stale['sourceRefresh']['workedRemovedRoadIds']);
		self::assertSame(1, $stale['sourceRefresh']['partialRemovedCount']);
		self::assertSame(array($partialId), $stale['sourceRefresh']['partialRemovedRoadIds']);

		try {
			Territory_Allocation_Cycles::refresh_source(
				'cycle-2030',
				array(
					'expectedVersion' => $saved['rowVersion'],
					'sourceRevision' => $stale['sourceRevision'],
					'targetSourceRevision' => $stale['sourceRefresh']['targetSourceRevision'],
				)
			);
			self::fail('A source refresh discarded marked road progress.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('progress_source_refresh_would_discard_marks', $error->error_code());
		}
		self::assertSame($stale['sourceRevision'], $this->db->currentCycle['source_revision']);
		self::assertSame(5, $this->db->currentCycle['row_version']);
		self::assertNotContains('territory.progress.source_refresh', array_column($this->db->auditRows, 'action_name'));
	}

	public function test_source_refresh_fails_closed_for_a_removed_worked_road(): void {
		$this->assertSourceRefreshRejectsSingleRemovedMark('worked');
	}

	public function test_source_refresh_fails_closed_for_a_removed_partially_worked_road(): void {
		$this->assertSourceRefreshRejectsSingleRemovedMark('partial');
	}

	public function test_source_refresh_preserves_all_marks_for_boundary_or_view_only_changes(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCardRoads(array('Alpha Road', 'Beta Road'), 17);
		$initial = Territory_Allocation_Cycles::detail('cycle-2030');
		$workedId = $initial['source']['roads'][0]['id'];
		$partialId = $initial['source']['roads'][1]['id'];
		$saved = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 4,
				'sourceRevision' => $initial['sourceRevision'],
				'workedRoadIds' => array($workedId),
				'partialRoadIds' => array($partialId),
			)
		);
		$this->installMapCardRoads(array('Alpha Road', 'Beta Road'), 18);
		$stale = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertSame(2, $stale['sourceRefresh']['unchangedRoadCount']);
		self::assertSame(0, $stale['sourceRefresh']['addedRoadCount']);
		self::assertSame(0, $stale['sourceRefresh']['removedRoadCount']);

		$refreshed = Territory_Allocation_Cycles::refresh_source(
			'cycle-2030',
			array(
				'expectedVersion' => $saved['rowVersion'],
				'sourceRevision' => $stale['sourceRevision'],
				'targetSourceRevision' => $stale['sourceRefresh']['targetSourceRevision'],
			)
		);
		self::assertSame(array($workedId), $refreshed['workedRoadIds']);
		self::assertSame(array($partialId), $refreshed['partialRoadIds']);
		self::assertSame(18.0, (float) $refreshed['source']['view']['zoom']);
	}

	public function test_source_refresh_translates_exact_roads_after_progress_identity_key_rotation(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCardRoads(array('Alpha Road', 'Beta Road'));
		$initial = Territory_Allocation_Cycles::detail('cycle-2030');
		$currentIds = array_column($initial['source']['roads'], 'id');
		$saved = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 4,
				'sourceRevision' => $initial['sourceRevision'],
				'workedRoadIds' => array($currentIds[0]),
				'partialRoadIds' => array($currentIds[1]),
			)
		);

		$captured = Security::decrypt_json(
			(string) $this->db->currentCycle['progress_payload_encrypted'],
			'territory.allocation_cycle.progress',
			'cycle-2030',
			null
		);
		$legacyIds = array('road_' . str_repeat('a', 40), 'road_' . str_repeat('b', 40));
		self::assertNotSame($currentIds, $legacyIds);
		foreach ($captured['source']['roads'] as $index => &$road) {
			$road['id'] = $legacyIds[$index];
		}
		unset($road);
		$legacyRevision = str_repeat('c', 64);
		$captured['source']['revision'] = $legacyRevision;
		$captured['workedRoadIds'] = array($legacyIds[0]);
		$captured['partialRoadIds'] = array($legacyIds[1]);
		$this->db->currentCycle['source_revision'] = $legacyRevision;
		$this->db->currentCycle['progress_payload_encrypted'] = Security::encrypt_json(
			$captured,
			'territory.allocation_cycle.progress',
			'cycle-2030',
			null
		);

		$stale = Territory_Allocation_Cycles::detail('cycle-2030');
		self::assertTrue($stale['sourceChanged']);
		self::assertSame(2, $stale['sourceRefresh']['unchangedRoadCount']);
		self::assertSame(0, $stale['sourceRefresh']['addedRoadCount']);
		self::assertSame(0, $stale['sourceRefresh']['removedRoadCount']);
		self::assertSame(1, $stale['sourceRefresh']['workedRetainedCount']);
		self::assertSame(1, $stale['sourceRefresh']['partialRetainedCount']);
		self::assertSame(0, $stale['sourceRefresh']['workedRemovedCount']);
		self::assertSame(0, $stale['sourceRefresh']['partialRemovedCount']);

		$refreshed = Territory_Allocation_Cycles::refresh_source(
			'cycle-2030',
			array(
				'expectedVersion' => $saved['rowVersion'],
				'sourceRevision' => $legacyRevision,
				'targetSourceRevision' => $stale['sourceRefresh']['targetSourceRevision'],
			)
		);

		self::assertSame(array($currentIds[0]), $refreshed['workedRoadIds']);
		self::assertSame(array($currentIds[1]), $refreshed['partialRoadIds']);
		self::assertSame($initial['sourceRevision'], $refreshed['sourceRevision']);
		self::assertFalse($refreshed['sourceChanged']);
	}

	public function test_source_reconciliation_is_direction_independent_but_requires_exact_geometry(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCard('Direction Road');
		$current = Territory_Allocation_Cycles::detail('cycle-2030')['source'];
		$roadId = $current['roads'][0]['id'];
		$latest = $current;
		$latest['revision'] = str_repeat('d', 64);
		$latest['roads'][0]['id'] = 'road_' . str_repeat('e', 40);
		$latest['roads'][0]['points'] = array_reverse($latest['roads'][0]['points']);

		$directionOnly = $this->invoke('source_refresh_summary', $current, $latest, array($roadId), array());
		self::assertSame(1, $directionOnly['unchangedRoadCount']);
		self::assertSame(1, $directionOnly['workedRetainedCount']);
		self::assertSame(0, $directionOnly['workedRemovedCount']);

		$latest['roads'][0]['points'][0]['lat'] += 0.000001;
		$edited = $this->invoke('source_refresh_summary', $current, $latest, array($roadId), array());
		self::assertSame(0, $edited['unchangedRoadCount']);
		self::assertSame(0, $edited['workedRetainedCount']);
		self::assertSame(1, $edited['workedRemovedCount']);
		self::assertSame(array($roadId), $edited['workedRemovedRoadIds']);
	}

	public function test_source_reconciliation_pairs_exact_duplicates_by_source_occurrence(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCard('Duplicate Road');
		$current = Territory_Allocation_Cycles::detail('cycle-2030')['source'];
		$current['roads'][0]['id'] = 'road_' . str_repeat('0', 40);
		$current['roads'][] = array_replace(
			$current['roads'][0],
			array('id' => 'road_' . str_repeat('a', 40))
		);
		$latest = $current;
		$latest['revision'] = str_repeat('b', 64);
		$latest['roads'][0]['id'] = 'road_' . str_repeat('c', 40);
		$latest['roads'][1]['id'] = 'road_' . str_repeat('d', 40);
		$currentIds = array_column($current['roads'], 'id');

		$reconciliation = $this->invoke(
			'source_refresh_reconciliation',
			$current,
			$latest,
			array($currentIds[1]),
			array($currentIds[0])
		);

		self::assertSame(
			array(
				$currentIds[0] => $latest['roads'][0]['id'],
				$currentIds[1] => $latest['roads'][1]['id'],
			),
			$reconciliation['roadIdMap']
		);
		self::assertSame(2, $reconciliation['summary']['unchangedRoadCount']);
		self::assertSame(1, $reconciliation['summary']['workedRetainedCount']);
		self::assertSame(1, $reconciliation['summary']['partialRetainedCount']);
	}

	public function test_completion_accepts_a_bound_source_that_still_matches_the_current_card(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCard('Ridge Road');
		$shown = Territory_Allocation_Cycles::detail('cycle-2030');
		$roadId = $shown['source']['roads'][0]['id'];
		$bound = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 4,
				'sourceRevision' => $shown['sourceRevision'],
				'workedRoadIds' => array($roadId),
				'partialRoadIds' => array(),
			)
		);

		$completed = Territory_Allocation_Cycles::complete(
			'cycle-2030',
			array(
				'expectedVersion' => $bound['rowVersion'],
				'dateCompleted' => '2030-08-17',
				'confirmIncomplete' => false,
				'sourceRevision' => $bound['sourceRevision'],
			)
		);

		self::assertSame('completed', $completed['status']);
		self::assertSame(array($roadId), $completed['workedRoadIds']);
		self::assertSame($bound['sourceRevision'], $completed['sourceRevision']);
		self::assertSame(6, $completed['rowVersion']);
	}

	public function test_stale_latest_revision_and_completion_leave_the_captured_source_untouched(): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCard('Initial Road');
		$initial = Territory_Allocation_Cycles::detail('cycle-2030');
		$bound = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 4,
				'sourceRevision' => $initial['sourceRevision'],
				'workedRoadIds' => array(),
				'partialRoadIds' => array(),
			)
		);
		$this->installMapCardRoads(array('Initial Road', 'New Road'));
		$stale = Territory_Allocation_Cycles::detail('cycle-2030');

		try {
			Territory_Allocation_Cycles::complete(
				'cycle-2030',
				array(
					'expectedVersion' => $bound['rowVersion'],
					'dateCompleted' => '2030-08-17',
					'confirmIncomplete' => true,
					'sourceRevision' => $stale['sourceRevision'],
				)
			);
			self::fail('A stale captured S-12 source was completed without reconciliation.');
		} catch (Domain_Error $error) {
			self::assertSame('progress_source_refresh_required', $error->error_code());
		}

		try {
			Territory_Allocation_Cycles::refresh_source(
				'cycle-2030',
				array(
					'expectedVersion' => $bound['rowVersion'],
					'sourceRevision' => $stale['sourceRevision'],
					'targetSourceRevision' => str_repeat('f', 64),
				)
			);
			self::fail('A stale latest S-12 revision was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('progress_latest_source_changed', $error->error_code());
		}

		$this->db->mapCard = null;
		try {
			Territory_Allocation_Cycles::complete(
				'cycle-2030',
				array(
					'expectedVersion' => $bound['rowVersion'],
					'dateCompleted' => '2030-08-17',
					'confirmIncomplete' => true,
					'sourceRevision' => $stale['sourceRevision'],
				)
			);
			self::fail('A captured source was completed after its current S-12 card was removed.');
		} catch (Domain_Error $error) {
			self::assertSame('progress_latest_map_required', $error->error_code());
		}
		self::assertSame($stale['sourceRevision'], $this->db->currentCycle['source_revision']);
		self::assertSame(5, $this->db->currentCycle['row_version']);
		self::assertSame('in_progress', $this->db->currentCycle['status']);
	}

	public function test_dashboard_keeps_current_cycles_ahead_of_a_separately_paged_history_and_uses_scalar_queries(): void {
		$this->db->currentSummaryRows = array($this->summaryRow('current-cycle', 5, true, 'in_progress'));
		for ($index = 0; $index < 650; ++$index) {
			$this->db->historySummaryRows[] = $this->summaryRow('history-' . $index, 5, false, 'completed');
		}

		$historyLimit = Territory_Allocation_Cycles::HISTORY_DEFAULT_LIMIT;
		$result = Territory_Allocation_Cycles::dashboard(null, true, 500);

		self::assertCount(1 + $historyLimit, $result['cycles']);
		self::assertSame('current-cycle', $result['cycles'][0]['id']);
		self::assertTrue($result['cycles'][0]['isCurrent']);
		self::assertTrue($result['cycles'][0]['hasMapCard']);
		self::assertSame('history-500', $result['cycles'][1]['id']);
		self::assertFalse($result['cycles'][1]['hasMapCard']);
		self::assertSame(
			array(
				'count' => 651,
				'currentCount' => 1,
				'historyCount' => 650,
				'inProgressCount' => 1,
				'completedCount' => 650,
				'cancelledCount' => 0,
				'roadCount' => 6510,
				'workedRoadCount' => 3255,
				'partialRoadCount' => 1302,
			),
			$result['stats']
		);
		self::assertSame(
			array(
				'historyOffset' => 500,
				'historyLimit' => $historyLimit,
				'historyReturned' => $historyLimit,
				'historyTotal' => 650,
				'historyHasPrevious' => true,
				'historyHasMore' => true,
			),
			$result['pagination']
		);

		$summaryQueries = array_filter(
			array_column($this->db->queryLog, 'query'),
			static fn(string $query): bool => str_contains($query, 'END has_map_card')
		);
		self::assertCount(2, $summaryQueries);
		foreach ($summaryQueries as $query) {
			self::assertStringNotContainsString('c.*', $query);
			self::assertStringNotContainsString('progress_payload_encrypted', $query);
			self::assertStringNotContainsString('key_id', $query);
			self::assertStringContainsString('LEFT JOIN %i cg', $query);
			self::assertStringContainsString('LEFT JOIN %i tg', $query);
			self::assertStringContainsString(
				"CASE WHEN c.current_slot = 1 AND c.status = 'in_progress' AND m.territory_id IS NOT NULL THEN 1 ELSE 0 END has_map_card",
				$query
			);
		}
		$auditMetadata = json_decode((string) ($this->db->auditRows[array_key_last($this->db->auditRows)]['metadata'] ?? ''), true);
		self::assertSame(1, $auditMetadata['current_count']);
		self::assertSame($historyLimit, $auditMetadata['history_count']);
		self::assertSame(500, $auditMetadata['history_offset']);
		self::assertSame($historyLimit, $auditMetadata['history_limit']);
		self::assertSame(650, $auditMetadata['history_total']);
	}

	public function test_inactive_group_history_is_global_only_and_deleted_or_missing_groups_are_denied(): void {
		$row = array(
			'territory_group_id' => 9,
			'territory_group_record_id' => 9,
			'territory_group_active' => 0,
			'territory_group_deleted_at' => null,
			'group_id' => 9,
			'cycle_group_record_id' => 9,
			'cycle_group_active' => 0,
			'cycle_group_deleted_at' => null,
		);
		$this->db->activeGroups = array(1, 2);
		$this->db->userGroups = array(1, 2);
		Access::refresh_user_groups(950038);
		$this->invoke('authorize_row', $row);
		self::addToAssertionCount(1);

		$this->db->userGroups = array(1);
		Access::refresh_user_groups(950038);
		$this->assertAuthorizationDenied($row);

		$this->db->userGroups = array(1, 2);
		Access::refresh_user_groups(950038);
		$deleted = $row;
		$deleted['cycle_group_deleted_at'] = '2031-08-05 12:00:00';
		$this->assertAuthorizationDenied($deleted);

		$missing = $row;
		$missing['territory_group_record_id'] = null;
		$this->assertAuthorizationDenied($missing);
	}

	public function test_inactive_nondeleted_history_detail_uses_its_stored_source_without_an_active_live_card_read(): void {
		$source = array(
			'revision' => str_repeat('a', 64),
			'view' => array(
				'center' => array('lat' => -29.85, 'lng' => 10.88),
				'zoom' => 17,
				'rotation' => 0,
			),
			'boundarySections' => array(array(
				array('lat' => -29.85, 'lng' => 10.87),
				array('lat' => -29.84, 'lng' => 10.88),
				array('lat' => -29.86, 'lng' => 10.89),
			)),
			'roads' => array(array(
				'id' => 'road_' . str_repeat('b', 40),
				'osmWayId' => null,
				'name' => 'Ridge Road',
				'points' => array(
					array('lat' => -29.85, 'lng' => 10.87),
					array('lat' => -29.84, 'lng' => 10.88),
				),
			)),
		);
		$this->db->currentCycle = array_merge(
			$this->summaryRow('inactive-history', 5, false, 'completed'),
			array(
				'group_id' => 9,
				'territory_group_id' => 9,
				'territory_group_record_id' => 9,
				'territory_group_active' => 0,
				'territory_group_deleted_at' => null,
				'cycle_group_record_id' => 9,
				'cycle_group_active' => 0,
				'cycle_group_deleted_at' => null,
				'progress_payload_encrypted' => Security::encrypt_json(
					array('version' => 1, 'source' => $source, 'workedRoadIds' => array()),
					'territory.allocation_cycle.progress',
					'inactive-history',
					9
				),
				'road_count' => 1,
				'worked_road_count' => 0,
				'partial_road_count' => 0,
			)
		);
		$this->db->activeGroups = array(1, 2);
		$this->db->userGroups = array(1, 2);
		Access::refresh_user_groups(950038);

		$result = Territory_Allocation_Cycles::detail('inactive-history');

		self::assertSame($source, $result['source']);
		self::assertSame(array(), $result['partialRoadIds']);
		self::assertSame(0, $result['partialRoadCount']);
		self::assertTrue($result['sourceBound']);
		self::assertNull($result['sourceChanged']);
		self::assertFalse($result['hasMapCard']);
		self::assertFalse((bool) array_filter(
			$this->db->queryLog,
			static fn(array $entry): bool => (bool) array_filter(
				$entry['args'],
				static fn(mixed $arg): bool => is_string($arg) && str_contains($arg, 'territory_map_cards')
			)
		));
	}

	public function test_authenticated_source_revalidation_enforces_map_geometry_bounds(): void {
		$source = array(
			'revision' => str_repeat('a', 64),
			'view' => array(
				'center' => array('lat' => -29.85, 'lng' => 10.88),
				'zoom' => 17,
				'rotation' => 0,
			),
			'boundarySections' => array(
				array(
					array('lat' => -29.85, 'lng' => 10.87),
					array('lat' => -29.84, 'lng' => 10.88),
					array('lat' => -29.86, 'lng' => 10.89),
				),
			),
			'roads' => array(
				array(
					'id' => 'road_' . str_repeat('b', 40),
					'osmWayId' => null,
					'name' => 'Ridge Road',
					'points' => array(
						array('lat' => -29.85, 'lng' => 10.87),
						array('lat' => -29.84, 'lng' => 10.88),
					),
				),
			),
		);
		self::assertSame($source, $this->invoke('stored_source', $source));

		$shortBoundary = $source;
		array_pop($shortBoundary['boundarySections'][0]);
		$this->assertStoredSourceRejected($shortBoundary);

		$duplicateRoadPoints = $source;
		$duplicateRoadPoints['roads'][0]['points'][1] = $duplicateRoadPoints['roads'][0]['points'][0];
		$this->assertStoredSourceRejected($duplicateRoadPoints);

		$longName = $source;
		$longName['roads'][0]['name'] = str_repeat('x', 301);
		$this->assertStoredSourceRejected($longName);

		$oversizedBoundary = $source;
		$oversizedBoundary['roads'] = array();
		$oversizedBoundary['boundarySections'] = array();
		foreach (array(0, 1) as $sectionIndex) {
			$section = array();
			for ($pointIndex = 0; $pointIndex < 501; ++$pointIndex) {
				$section[] = array(
					'lat' => -29.9 + ($sectionIndex * 0.01) + ($pointIndex * 0.000001),
					'lng' => 10.8 + ($pointIndex * 0.000001),
				);
			}
			$oversizedBoundary['boundarySections'][] = $section;
		}
		$this->assertStoredSourceRejected($oversizedBoundary);
	}

	private function assertSourceRefreshRejectsSingleRemovedMark(string $state): void {
		$this->db->currentCycle['status'] = 'in_progress';
		$this->db->currentCycle['date_completed'] = null;
		$this->db->currentCycle['completed_by'] = null;
		$this->installMapCardRoads(array('Alpha Road', 'Marked Old Road'));
		$initial = Territory_Allocation_Cycles::detail('cycle-2030');
		$markedId = $initial['source']['roads'][1]['id'];
		$isWorked = 'worked' === $state;
		$saved = Territory_Allocation_Cycles::update_progress(
			'cycle-2030',
			array(
				'expectedVersion' => 4,
				'sourceRevision' => $initial['sourceRevision'],
				'workedRoadIds' => $isWorked ? array($markedId) : array(),
				'partialRoadIds' => $isWorked ? array() : array($markedId),
			)
		);
		$this->installMapCard('Alpha Road');
		$stale = Territory_Allocation_Cycles::detail('cycle-2030');

		self::assertSame($isWorked ? 1 : 0, $stale['sourceRefresh']['workedRemovedCount']);
		self::assertSame($isWorked ? 0 : 1, $stale['sourceRefresh']['partialRemovedCount']);
		try {
			Territory_Allocation_Cycles::refresh_source(
				'cycle-2030',
				array(
					'expectedVersion' => $saved['rowVersion'],
					'sourceRevision' => $stale['sourceRevision'],
					'targetSourceRevision' => $stale['sourceRefresh']['targetSourceRevision'],
				)
			);
			self::fail(sprintf('A source refresh discarded a removed %s road mark.', $state));
		} catch (Domain_Error $error) {
			self::assertSame('progress_source_refresh_would_discard_marks', $error->error_code());
		}

		self::assertSame($stale['sourceRevision'], $this->db->currentCycle['source_revision']);
		self::assertSame(5, $this->db->currentCycle['row_version']);
		self::assertNotContains('territory.progress.source_refresh', array_column($this->db->auditRows, 'action_name'));
	}

	/** @param array<string,mixed> $source */
	private function assertStoredSourceRejected(array $source): void {
		try {
			$this->invoke('stored_source', $source);
			self::fail('An invalid authenticated progress source was accepted.');
		} catch (RuntimeException) {
			self::addToAssertionCount(1);
		}
	}

	/** @return array<string,mixed> */
	private function summaryRow(string $id, int $number, bool $current, string $status): array {
		return array(
			'id' => $id,
			'territory_id' => 'territory-' . $number,
			'group_id' => null,
			'allocation_type' => 'midweek_group',
			'allocation_purpose' => 'convention_campaign',
			'assigned_date' => '2031-08-05',
			'estimated_completion_date' => '2031-08-19',
			'status' => $status,
			'date_completed' => 'completed' === $status ? '2031-08-17' : null,
			'current_slot' => $current ? 1 : null,
			'source_revision' => str_repeat('a', 64),
			'road_count' => 10,
			'worked_road_count' => 5,
			'partial_road_count' => 2,
			'row_version' => 1,
			'created_at' => '2031-08-05 09:00:00',
			'updated_at' => '2031-08-17 16:00:00',
			'territory_number' => $number,
			'territory_locality' => 'Territory ' . $number,
			'territory_type' => 'house_to_house',
			'has_map_card' => $current && 'in_progress' === $status ? 1 : 0,
		);
	}

	/** @param array<string,mixed> $row */
	private function assertAuthorizationDenied(array $row): void {
		try {
			$this->invoke('authorize_row', $row);
			self::fail('An unauthorized historical group reference was accepted.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
		}
	}

	private function installMapCard(string $roadName): void {
		$this->installMapCardRoads(array($roadName));
	}

	/** @param list<string> $roadNames */
	private function installMapCardRoads(array $roadNames, int $zoom = 17): void {
		$highlights = array();
		foreach ($roadNames as $index => $roadName) {
			$offset = $index * 0.0001;
			$highlights[] = array(
				'osmWayId' => null,
				'name' => $roadName,
				'points' => array(
					array('lat' => -29.85 + $offset, 'lng' => 10.87 + $offset),
					array('lat' => -29.84 + $offset, 'lng' => 10.88 + $offset),
				),
			);
		}
		$metadata = array(
			'version' => 4,
			'view' => array(
				'center' => array('lat' => -29.8492, 'lng' => 10.8791),
				'zoom' => $zoom,
				'rotation' => 0,
			),
			'boundarySections' => array(array(
				array('lat' => -29.85, 'lng' => 10.87),
				array('lat' => -29.84, 'lng' => 10.88),
				array('lat' => -29.86, 'lng' => 10.89),
			)),
			'highlights' => $highlights,
			'roadStyle' => array('color' => '#15803d', 'opacity' => 0.35),
			'attribution' => '© OpenStreetMap contributors',
		);
		$this->db->mapCard = array(
			'territory_id' => 'territory-5',
			'group_id' => null,
			'card_payload_encrypted' => Security::encrypt_json(
				$metadata,
				'territory.map_card.payload',
				'territory-5',
				null
			),
		);
	}

	private function invoke(string $method, mixed ...$args): mixed {
		return (new ReflectionMethod(Territory_Allocation_Cycles::class, $method))->invoke(null, ...$args);
	}
}
