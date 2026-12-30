<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Group_Builder;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Support_Digest_Lock;
use PHPUnit\Framework\TestCase;

final class GroupBuilderWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var list<array<string,mixed>> */
	public array $groups = array();
	/** @var list<array{user_id:int,group_id:int,revoked_at:?string}> */
	public array $scopeRows = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var list<array<string,mixed>> */
	public array $plans = array();
	/** @var array<string,array<string,mixed>> */
	public array $families = array();
	/** @var list<array<string,mixed>> */
	public array $familyMembers = array();
	/** @var array<string,array<string,mixed>> */
	public array $emergencyInvites = array();
	/** @var array<string,array<string,mixed>> */
	public array $emergencyRecords = array();
	/** @var array<string,array<string,mixed>> */
	public array $deletionRequests = array();
	/** @var array<string,array<string,mixed>> */
	public array $publicSessions = array();
	/** @var list<array{participant_id:string,wp_user_id:int}> */
	public array $userLinks = array();
	/** @var array<string,array<string,mixed>> */
	public array $reports = array();
	/** @var array<string,array<string,mixed>> */
	public array $assignments = array();
	/** @var list<array<string,mixed>> */
	public array $territories = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var list<string> */
	public array $queries = array();
	public ?string $forceZeroUpdateTable = null;
	public bool $failAudit = false;
	public bool $shortScopeRevocation = false;
	public bool $throwOnReleaseLock = false;
	/** @var mixed */
	private mixed $snapshot = null;

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = $args[$index++] ?? '';
				return match ($match[0]) {
					'%i' => '`' . str_replace('`', '``', (string) $value) . '`',
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => "'" . str_replace("'", "''", (string) $value) . "'",
				};
			},
			$query
		);
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if ('START TRANSACTION' === $query) {
			$this->snapshot = $this->state();
			return 1;
		}
		if ('ROLLBACK' === $query) {
			if (is_array($this->snapshot)) {
				$this->restore($this->snapshot);
			}
			$this->snapshot = null;
			return 1;
		}
		if ('COMMIT' === $query) {
			$this->snapshot = null;
			return 1;
		}
		if (str_starts_with($query, 'SAVEPOINT ') || str_starts_with($query, 'RELEASE SAVEPOINT ') || str_starts_with($query, 'ROLLBACK TO SAVEPOINT ')) {
			return 1;
		}
		if (preg_match("/UPDATE `wp_clm_emergency_invites` SET disabled = 1, revoked_at = '([^']+)', updated_at = '[^']+' WHERE group_id = (\d+) AND disabled = 0/", $query, $match)) {
			$count = 0;
			foreach ($this->emergencyInvites as $id => $row) {
				if ((int) $row['group_id'] !== (int) $match[2] || 0 !== (int) $row['disabled']) continue;
				$this->emergencyInvites[$id]['disabled'] = 1;
				$this->emergencyInvites[$id]['revoked_at'] = $match[1];
				$this->emergencyInvites[$id]['updated_at'] = $match[1];
				++$count;
			}
			return $count;
		}
		if (preg_match("/DELETE FROM `wp_clm_public_sessions` WHERE purpose = 'emergency' AND group_id = (\d+)/", $query, $match)) {
			$count = 0;
			foreach ($this->publicSessions as $id => $row) {
				if ('emergency' !== (string) $row['purpose'] || (int) $row['group_id'] !== (int) $match[1]) continue;
				unset($this->publicSessions[$id]);
				++$count;
			}
			return $count;
		}
		if (preg_match("/UPDATE `wp_clm_overseer_groups` SET revoked_at = '([^']+)' WHERE group_id = (\d+) AND revoked_at IS NULL/", $query, $match)) {
			$count = 0;
			foreach ($this->scopeRows as $index => $row) {
				if ((int) $row['group_id'] !== (int) $match[2] || null !== $row['revoked_at']) continue;
				$this->scopeRows[$index]['revoked_at'] = $match[1];
				++$count;
				if ($this->shortScopeRevocation) break;
			}
			return $count;
		}
		return 1;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ('SELECT DATABASE()' === $query) {
			return 'group_builder_test';
		}
		if (str_contains($query, 'GET_LOCK(')) {
			return '1';
		}
		if (str_contains($query, 'RELEASE_LOCK(')) {
			if ($this->throwOnReleaseLock) {
				throw new RuntimeException('forced coordination-lock release failure');
			}
			return '1';
		}
		if (preg_match('/SELECT id FROM `wp_clm_groups` WHERE id = (\d+)/', $query, $match)) {
			foreach ($this->groups as $group) {
				if ((int) $group['id'] === (int) $match[1] && 1 === (int) $group['active'] && null === $group['deleted_at']) {
					return (string) $group['id'];
				}
			}
			return null;
		}
		if (preg_match('/SELECT id FROM `wp_clm_participants` WHERE group_id = (\d+) ORDER BY BINARY id LIMIT 1 FOR UPDATE/', $query, $match)) {
			foreach ($this->participants as $participant) {
				if ((int) $participant['group_id'] === (int) $match[1]) {
					return (string) $participant['id'];
				}
			}
			return null;
		}
		if (preg_match('/SELECT 1 FROM `wp_clm_territories` WHERE allocation_group_id = (\d+)/', $query, $match)) {
			foreach ($this->territories as $territory) {
				if ((int) ($territory['allocation_group_id'] ?? 0) === (int) $match[1]) return '1';
			}
			return null;
		}
		return null;
	}

	/** @return list<string> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		if (str_contains($query, 'SELECT id FROM `wp_clm_groups`') && str_contains($query, 'active = 1')) {
			$rows = array_values(array_filter($this->groups, static fn (array $row): bool => 1 === (int) $row['active'] && null === $row['deleted_at']));
			usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
			return array_map(static fn (array $row): string => (string) $row['id'], $rows);
		}
		if (str_contains($query, 'FROM `wp_clm_overseer_groups` og') && preg_match('/WHERE og.user_id = (\d+)/', $query, $match)) {
			$userId = (int) $match[1];
			$active = array_fill_keys(
				array_map(
					static fn (array $row): int => (int) $row['id'],
					array_values(array_filter($this->groups, static fn (array $row): bool => 1 === (int) $row['active'] && null === $row['deleted_at']))
				),
				true
			);
			$groups = array();
			foreach ($this->scopeRows as $row) {
				if ($row['user_id'] === $userId && null === $row['revoked_at'] && isset($active[$row['group_id']])) {
					$groups[] = (string) $row['group_id'];
				}
			}
			sort($groups, SORT_NUMERIC);
			return $groups;
		}
		if (str_contains($query, 'SELECT user_id FROM `wp_clm_overseer_groups`') && preg_match('/group_id = (\d+)/', $query, $match)) {
			return array_map(
				static fn (array $row): string => (string) $row['user_id'],
				array_values(array_filter(
					$this->scopeRows,
					static fn (array $row): bool => (int) $row['group_id'] === (int) $match[1] && null === $row['revoked_at']
				))
			);
		}
		return array();
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, mixed $output = null): ?array {
		unset($output);
		$this->queries[] = $query;
		if (str_contains($query, '`wp_clm_group_builder_plans`') && str_contains($query, "status = 'draft'")) {
			foreach ($this->plans as $row) {
				if (self::DRAFT === ($row['status'] ?? '')) {
					return $row;
				}
			}
			return null;
		}
		if (str_contains($query, '`wp_clm_settings`')) {
			return null;
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, mixed $output = null): array {
		unset($output);
		$this->queries[] = $query;
		if (str_contains($query, 'FROM `wp_clm_groups`')) {
			$activeOnly = str_contains($query, 'active = 1');
			$rows = array_values(
				array_filter(
					$this->groups,
					static fn (array $row): bool => null === ($row['deleted_at'] ?? null)
						&& null === ($row['merged_into_group_id'] ?? null)
						&& (! $activeOnly || 1 === (int) $row['active'])
				)
			);
			if (str_contains($query, 'ORDER BY id')) {
				usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
			} else {
				usort($rows, static fn (array $a, array $b): int => array($a['display_order'], $a['id']) <=> array($b['display_order'], $b['id']));
			}
			return $rows;
		}
		if (str_contains($query, 'FROM `wp_clm_participants`')) {
			if (str_contains($query, 'WHERE id IN')) {
				$participantIds = self::stringList($query, 'id');
				$rows = array_values(
					array_filter(
						$this->participants,
						static fn (array $row): bool => in_array((string) $row['id'], $participantIds, true)
					)
				);
				usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
				return $rows;
			}
			$groupIds = self::intList($query, 'group_id');
			$siteDate = preg_match("/join_date <= '(\d{4}-\d{2}-\d{2})'/", $query, $dateMatch)
				? $dateMatch[1]
				: null;
			$requiresNoLeaveDate = str_contains($query, 'AND leave_date IS NULL ');
			$rows = array_values(
				array_filter(
					$this->participants,
					static fn (array $row): bool => in_array((int) $row['group_id'], $groupIds, true)
						&& (null === $siteDate || empty($row['join_date']) || (string) $row['join_date'] <= $siteDate)
						&& (! $requiresNoLeaveDate || null === ($row['leave_date'] ?? null))
				)
			);
			if (str_contains($query, 'ORDER BY BINARY id') || str_contains($query, 'FOR UPDATE')) {
				usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
			} else {
				usort(
					$rows,
					static fn (array $a, array $b): int => array($a['last_name'], $a['first_name'], $a['id']) <=> array($b['last_name'], $b['first_name'], $b['id'])
				);
			}
			return $rows;
		}
		if (str_contains($query, 'FROM `wp_clm_emergency_families`')) {
			$rows = array_values($this->families);
			usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
			return $rows;
		}
		if (str_contains($query, 'FROM `wp_clm_emergency_invites`')) {
			$rows = array_values($this->emergencyInvites);
			usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
			return $rows;
		}
		if (str_contains($query, 'FROM `wp_clm_emergency_family_members`')) {
			$familyIds = self::stringList($query, 'family_id');
			return array_values(
				array_filter(
					$this->familyMembers,
					static fn (array $row): bool => in_array((string) $row['family_id'], $familyIds, true)
				)
			);
		}
		if (str_contains($query, 'FROM `wp_clm_user_links`')) {
			$participantIds = self::stringList($query, 'participant_id');
			return array_values(
				array_filter(
					$this->userLinks,
					static fn (array $row): bool => in_array((string) $row['participant_id'], $participantIds, true)
				)
			);
		}
		if (str_contains($query, 'FROM `wp_clm_overseer_groups`')) {
			$userIds = self::intList($query, 'user_id');
			return array_values(
				array_filter(
					$this->scopeRows,
					static fn (array $row): bool => in_array((int) $row['user_id'], $userIds, true) && null === $row['revoked_at']
				)
			);
		}
		if (str_contains($query, 'FROM `wp_clm_public_sessions`')) {
			$familyIds = self::stringList($query, 'target_id');
			return array_values(
				array_filter(
					$this->publicSessions,
					static fn (array $row): bool => 'emergency' === (string) $row['purpose'] && in_array((string) $row['target_id'], $familyIds, true)
				)
			);
		}
		if (str_contains($query, 'FROM `wp_clm_emergency_records`')) {
			$familyIds = self::stringList($query, 'family_id');
			return array_values(
				array_filter(
					$this->emergencyRecords,
					static fn (array $row): bool => in_array((string) $row['family_id'], $familyIds, true)
				)
			);
		}
		if (str_contains($query, 'FROM `wp_clm_emergency_deletion_requests`')) {
			$familyIds = self::stringList($query, 'family_id');
			$recordIds = self::stringList($query, 'record_id');
			return array_values(
				array_filter(
					$this->deletionRequests,
					static fn (array $row): bool => in_array((string) ($row['family_id'] ?? ''), $familyIds, true)
						|| in_array((string) ($row['record_id'] ?? ''), $recordIds, true)
				)
			);
		}
		return array();
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		if (str_ends_with($table, 'clm_audit_log')) {
			if ($this->failAudit) {
				$this->last_error = 'forced audit failure';
				return false;
			}
			$this->auditRows[] = $data;
			$this->insert_id = count($this->auditRows);
			return 1;
		}
		if (str_ends_with($table, 'clm_group_builder_plans')) {
			$this->insert_id = (array() === $this->plans) ? 1 : max(array_map(static fn (array $row): int => (int) $row['id'], $this->plans)) + 1;
			$this->plans[] = array_merge(array('id' => $this->insert_id), $data);
			return 1;
		}
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($formats, $whereFormats);
		if (null !== $this->forceZeroUpdateTable && str_ends_with($table, $this->forceZeroUpdateTable)) {
			return 0;
		}
		if (str_ends_with($table, 'clm_group_builder_plans')) {
			foreach ($this->plans as $index => $row) {
				if ((int) $row['id'] !== (int) ($where['id'] ?? 0)) {
					continue;
				}
				if (isset($where['version']) && (int) $row['version'] !== (int) $where['version']) {
					return 0;
				}
				$this->plans[$index] = array_merge($row, $data);
				return 1;
			}
			return 0;
		}
		if (str_ends_with($table, 'clm_participants')) {
			$id = (string) ($where['id'] ?? '');
			if (! isset($this->participants[$id]) || ! self::matches($this->participants[$id], $where)) {
				return 0;
			}
			$this->participants[$id] = array_merge($this->participants[$id], $data);
			return 1;
		}
		if (str_ends_with($table, 'clm_groups')) {
			$id = (int) ($where['id'] ?? 0);
			foreach ($this->groups as $index => $group) {
				if ((int) $group['id'] !== $id || ! self::matches($group, $where)) {
					continue;
				}
				$this->groups[$index] = array_merge($group, $data);
				return 1;
			}
			return 0;
		}
		if (str_ends_with($table, 'clm_emergency_families')) {
			$id = (string) ($where['id'] ?? '');
			if (! isset($this->families[$id]) || ! self::matches($this->families[$id], $where)) {
				return 0;
			}
			$this->families[$id] = array_merge($this->families[$id], $data);
			return 1;
		}
		foreach (array(
			'clm_emergency_invites' => 'emergencyInvites',
			'clm_emergency_records' => 'emergencyRecords',
			'clm_emergency_deletion_requests' => 'deletionRequests',
		) as $suffix => $property) {
			if (! str_ends_with($table, $suffix)) {
				continue;
			}
			$id = (string) ($where['id'] ?? '');
			if (! isset($this->{$property}[$id]) || ! self::matches($this->{$property}[$id], $where)) {
				return 0;
			}
			$this->{$property}[$id] = array_merge($this->{$property}[$id], $data);
			return 1;
		}
		return 0;
	}

	/** @param array<string,mixed> $where */
	public function delete(string $table, array $where, array $whereFormats = array()): int|false {
		unset($whereFormats);
		if (str_ends_with($table, 'clm_group_builder_plans')) {
			$before = count($this->plans);
			$this->plans = array_values(
				array_filter(
					$this->plans,
					static fn (array $row): bool => ! self::matches($row, $where)
				)
			);
			return $before - count($this->plans);
		}
		if (str_ends_with($table, 'clm_public_sessions')) {
			$id = (string) ($where['id'] ?? '');
			if (! isset($this->publicSessions[$id]) || ! self::matches($this->publicSessions[$id], $where)) {
				return 0;
			}
			unset($this->publicSessions[$id]);
			return 1;
		}
		return 0;
	}

	private const DRAFT = 'draft';

	/** @return array<string,mixed> */
	private function state(): array {
		return array(
			'groups' => $this->groups,
			'scopeRows' => $this->scopeRows,
			'participants' => $this->participants,
			'plans' => $this->plans,
			'families' => $this->families,
			'familyMembers' => $this->familyMembers,
			'emergencyInvites' => $this->emergencyInvites,
			'emergencyRecords' => $this->emergencyRecords,
			'deletionRequests' => $this->deletionRequests,
			'publicSessions' => $this->publicSessions,
			'userLinks' => $this->userLinks,
			'reports' => $this->reports,
			'assignments' => $this->assignments,
			'territories' => $this->territories,
			'auditRows' => $this->auditRows,
			'insert_id' => $this->insert_id,
		);
	}

	/** @param array<string,mixed> $state */
	private function restore(array $state): void {
		foreach ($state as $key => $value) {
			$this->{$key} = $value;
		}
	}

	/** @return list<int> */
	private static function intList(string $query, string $column): array {
		if (! preg_match('/`' . preg_quote($column, '/') . '`? IN \(([0-9, ]+)\)/', $query, $match)
			&& ! preg_match('/' . preg_quote($column, '/') . ' IN \(([0-9, ]+)\)/', $query, $match)
		) {
			return array();
		}
		return array_map('intval', preg_split('/,\s*/', $match[1]) ?: array());
	}

	/** @return list<string> */
	private static function stringList(string $query, string $column): array {
		if (! preg_match('/' . preg_quote($column, '/') . ' IN \(([^)]+)\)/', $query, $match)) {
			return array();
		}
		preg_match_all("/'([^']*)'/", $match[1], $ids);
		return $ids[1] ?? array();
	}

	/** @param array<string,mixed> $row @param array<string,mixed> $where */
	private static function matches(array $row, array $where): bool {
		foreach ($where as $key => $value) {
			if (! array_key_exists($key, $row) || (string) $row[$key] !== (string) $value) {
				return false;
			}
		}
		return true;
	}
}

final class GroupBuilderTest extends TestCase {
	private mixed $originalWpdb;
	private GroupBuilderWpdb $db;
	private static int $nextUserId = 9100;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->db = new GroupBuilderWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_user_meta'] = array();
		$GLOBALS['clm_test_user_meta_updates'] = array();
		$GLOBALS['clm_test_current_user_id'] = ++self::$nextUserId;
		$GLOBALS['clm_test_session_token'] = 'group-builder-session';
		$GLOBALS['clm_test_sessions'] = array();
		$GLOBALS['clm_test_session_destructions'] = array();
		$GLOBALS['clm_test_ssl'] = true;
		$userId = (int) $GLOBALS['clm_test_current_user_id'];
		$GLOBALS['clm_test_users'][$userId] = new WP_User(
			$userId,
			array(Capabilities::ROLE_COORDINATOR),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
				Capabilities::MANAGE_GROUP_MEMBERS => true,
				Capabilities::MANAGE_EMERGENCY => true,
			)
		);
		$this->resetLocks();
		$this->seedCongregation($userId);
	}

	protected function tearDown(): void {
		$this->resetLocks();
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_session_token'] = '';
	}

	public function test_get_without_a_draft_seeds_live_membership_and_does_not_write_a_plan(): void {
		$plan = Group_Builder::get();

		self::assertFalse($plan['hasDraft']);
		self::assertSame(0, $plan['version']);
		self::assertSame(0, $plan['pendingMoves']);
		self::assertSame('2026-08-01 00:00:00', $plan['groups'][0]['updatedAt']);
		self::assertSame(1, $plan['participants'][0]['proposedGroupId']);
		self::assertSame(array(), $this->db->plans);
		self::assertSame('group.builder.read', $this->db->auditRows[0]['action_name'] ?? null);
	}

	public function test_save_persists_assignments_without_moving_live_group_ids(): void {
		$saved = $this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array(
					'ann' => 2,
					'ben' => 1,
				),
			)
		);

		self::assertTrue($saved['hasDraft']);
		self::assertSame(1, $saved['version']);
		self::assertSame(1, $saved['pendingMoves']);
		self::assertSame(2, $this->proposed('ann', $saved));
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
		self::assertSame('group.builder.save', $this->lastAudit());
		$stored = $this->db->plans[0];
		$payload = Security::decrypt_json((string) $stored['payload_encrypted'], 'group.builder.plan', (string) $stored['public_id'], null);
		self::assertSame(3, $payload['formatVersion']);
		self::assertSame(array(1, 2), $payload['baseGroupIds']);
		self::assertSame(array('ann' => 1, 'ben' => 1), $payload['baseAssignments']);
		self::assertSame(array('ann' => 2, 'ben' => 1), $payload['assignments']);
		self::assertSame(
			array(
				array('groupId' => 1, 'overseerParticipantId' => null, 'assistantParticipantId' => null),
				array('groupId' => 2, 'overseerParticipantId' => null, 'assistantParticipantId' => null),
			),
			$payload['baseLeadership']
		);
		self::assertSame($payload['baseLeadership'], $payload['leadership']);
		self::assertSame(array(), $payload['retiredGroupIds']);
	}

	public function test_stale_expected_version_is_rejected(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));

		try {
			$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 1, 'ben' => 2)));
			self::fail('Expected a stale builder draft to fail closed.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_conflict', $error->error_code());
		}
		self::assertSame(2, $this->proposed('ann', Group_Builder::get()));
	}

	public function test_save_rejects_a_stale_live_membership_baseline(): void {
		$loaded = Group_Builder::get();
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 1, 'ben' => 1)));
		$staleLiveRevision = (string) $loaded['liveRevision'];

		$this->db->participants['ann']['group_id'] = 2;
		try {
			Group_Builder::save(
				array(
					'expectedVersion' => 1,
					'expectedLiveRevision' => $staleLiveRevision,
					'assignments' => array('ann' => 1, 'ben' => 1),
				)
			);
			self::fail('Expected a stale live-membership baseline to fail closed.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_conflict', $error->error_code());
		}

		$current = Group_Builder::get();
		self::assertNotSame($staleLiveRevision, $current['liveRevision']);
		self::assertSame(1, $current['version']);
		self::assertSame(2, $this->proposed('ann', $current));
		self::assertSame(2, (int) $this->db->participants['ann']['group_id']);
	}

	public function test_three_way_reconciliation_blocks_divergent_live_changes_until_the_draft_is_rebased(): void {
		$userId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->db->groups[] = $this->group(3, 'east', 'East');
		$this->db->scopeRows[] = array('user_id' => $userId, 'group_id' => 3, 'revoked_at' => null);
		$this->resetLocks();
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));

		$this->db->participants['ann']['group_id'] = 3;
		$conflicted = Group_Builder::get();
		self::assertTrue($conflicted['hasConflicts']);
		self::assertSame('participant_changed', $conflicted['conflicts'][0]['type']);
		self::assertSame('ann', $conflicted['conflicts'][0]['participantId']);
		self::assertSame(1, $conflicted['conflicts'][0]['baseGroupId']);
		self::assertSame(3, $conflicted['conflicts'][0]['liveGroupId']);
		self::assertSame(2, $conflicted['conflicts'][0]['proposedGroupId']);

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected a divergent live membership edit to block the push.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_conflict', $error->error_code());
		}
		self::assertSame(3, (int) $this->db->participants['ann']['group_id']);

		$rebased = $this->savePlan(array('expectedVersion' => 1, 'assignments' => array('ann' => 2, 'ben' => 1)));
		self::assertFalse($rebased['hasConflicts']);
		self::assertSame(2, $rebased['version']);
		$result = Group_Builder::push(array('expectedVersion' => 2, 'confirm' => true));
		self::assertSame(1, $result['moved']);
		self::assertSame(2, (int) $this->db->participants['ann']['group_id']);
	}

	public function test_reconciliation_keeps_nonconflicting_live_changes_and_new_participants(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 1, 'ben' => 1)));
		$this->db->participants['ann']['group_id'] = 2;
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'New', 2);

		$reconciled = Group_Builder::get();
		self::assertFalse($reconciled['hasConflicts']);
		self::assertSame(2, $this->proposed('ann', $reconciled));
		self::assertSame(2, $this->proposed('cam', $reconciled));
		$result = Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
		self::assertSame(0, $result['moved']);
		self::assertSame(2, (int) $this->db->participants['cam']['group_id']);
	}

	public function test_removed_participant_with_a_planned_move_conflicts_but_can_be_dropped_by_saving_again(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));
		unset($this->db->participants['ann']);

		$conflicted = Group_Builder::get();
		self::assertTrue($conflicted['hasConflicts']);
		self::assertSame('participant_removed', $conflicted['conflicts'][0]['type']);
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected a removed participant with a planned move to block the push.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_conflict', $error->error_code());
		}

		$rebased = $this->savePlan(array('expectedVersion' => 1, 'assignments' => array('ben' => 1)));
		self::assertFalse($rebased['hasConflicts']);
		self::assertCount(1, $rebased['participants']);
		self::assertSame(0, Group_Builder::push(array('expectedVersion' => 2, 'confirm' => true))['moved']);
	}

	public function test_unassigned_names_can_be_saved_but_not_pushed(): void {
		$saved = $this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array(
					'ann' => null,
					'ben' => 1,
				),
			)
		);
		self::assertNull($this->proposed('ann', $saved));
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected an unassigned builder plan to be refused.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_unassigned', $error->error_code());
		}
	}

	public function test_push_moves_current_membership_and_reencrypts_private_payloads(): void {
		$private = array('notes' => 'keep-private', 'awayPeriods' => array());
		$this->db->participants['ann']['private_payload_encrypted'] = Security::encrypt_json($private, 'participant.private', 'ann', 1);
		$this->db->reports['r1'] = array('id' => 'r1', 'participant_id' => 'ann', 'group_id' => 1);
		$this->db->assignments['a1'] = array('id' => 'a1', 'participant_id' => 'ann', 'group_id' => 1);
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));

		$result = Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));

		self::assertSame(1, $result['moved']);
		self::assertSame(2, (int) $this->db->participants['ann']['group_id']);
		self::assertSame(1, (int) $this->db->participants['ben']['group_id']);
		self::assertSame(1, (int) $this->db->reports['r1']['group_id']);
		self::assertSame(1, (int) $this->db->assignments['a1']['group_id']);
		self::assertSame(
			$private,
			Security::decrypt_json((string) $this->db->participants['ann']['private_payload_encrypted'], 'participant.private', 'ann', 2)
		);
		self::assertSame(array(), $this->db->plans);
		self::assertSame('group.builder.push', $this->lastAudit());
		self::assertFalse((bool) array_filter($this->db->queries, static fn (string $query): bool => str_contains($query, 'wp_clm_field_service_reports') && str_contains($query, 'UPDATE')));
	}

	public function test_post_commit_lock_release_exceptions_do_not_turn_a_committed_push_into_a_retryable_failure(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));
		$this->db->throwOnReleaseLock = true;
		$pushQueryStart = count($this->db->queries);

		$result = Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));

		self::assertSame(1, $result['moved']);
		self::assertSame(2, (int) $this->db->participants['ann']['group_id']);
		self::assertSame(array(), $this->db->plans);
		$pushQueries = array_slice($this->db->queries, $pushQueryStart);
		$commitIndex = array_search('COMMIT', $pushQueries, true);
		$releaseIndexes = array_keys(
			array_filter(
				$pushQueries,
				static fn (string $query): bool => str_contains($query, 'RELEASE_LOCK(')
			)
		);
		self::assertNotFalse($commitIndex);
		self::assertCount(2, $releaseIndexes);
		self::assertTrue((bool) array_product(array_map(static fn (int $index): bool => $index > $commitIndex, $releaseIndexes)));
		self::assertFalse((new ReflectionProperty(Access::class, 'provisioning_lock_held'))->getValue());
		self::assertFalse((new ReflectionProperty(Support_Digest_Lock::class, 'held'))->getValue());

		$this->db->throwOnReleaseLock = false;
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected the committed push to have consumed its draft and reject a retry.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_conflict', $error->error_code());
		}
		self::assertSame(2, (int) $this->db->participants['ann']['group_id']);
		self::assertCount(1, array_filter($this->db->auditRows, static fn (array $row): bool => 'group.builder.push' === ($row['action_name'] ?? null)));
	}

	public function test_retirement_push_moves_current_membership_and_retires_group_without_rewriting_history(): void {
		$this->grantManageAccess();
		$actorId = (int) $GLOBALS['clm_test_current_user_id'];
		$otherUserId = 999999;
		$GLOBALS['clm_test_users'][$otherUserId] = new WP_User($otherUserId);
		$this->db->scopeRows[] = array('user_id' => $otherUserId, 'group_id' => 2, 'revoked_at' => null);
		$GLOBALS['clm_test_sessions'][$actorId] = array(
			'group-builder-session' => array('login' => 1),
			'other-session' => array('login' => 1),
		);
		$GLOBALS['clm_test_sessions'][$otherUserId] = array('other-user-session' => array('login' => 1));
		$GLOBALS['clm_test_session_destructions'] = array();
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'South', 2, true);
		$this->db->groups[1]['primary_participant_id'] = 'cam';
		$this->db->reports['r-south'] = array('id' => 'r-south', 'participant_id' => 'cam', 'group_id' => 2);
		$this->db->assignments['a-south'] = array('id' => 'a-south', 'participant_id' => 'cam', 'group_id' => 2);
		$this->db->emergencyInvites['invite-south'] = array(
			'id' => 'invite-south',
			'family_id' => 'family-south',
			'group_id' => 2,
			'disabled' => 0,
			'revoked_at' => null,
			'updated_at' => '2026-08-01 00:00:00',
		);
		$this->db->publicSessions['session-south'] = array(
			'id' => 'session-south',
			'purpose' => 'emergency',
			'target_id' => 'family-south',
			'group_id' => 2,
		);

		$saved = $this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
				'retiredGroupIds' => array(2),
			)
		);

		self::assertSame(array(2), $saved['retiredGroupIds']);
		self::assertSame(1, $saved['pendingRetirements']);
		self::assertTrue($saved['groups'][1]['retirementPlanned']);
		self::assertSame('cam', $saved['groups'][1]['proposedOverseerParticipantId']);
		self::assertFalse($saved['hasLeadershipIssues']);
		self::assertSame(array('retiresOnPush'), $saved['analysis']['groups'][1]['warnings']);
		$saveAudits = array_values(array_filter($this->db->auditRows, static fn (array $row): bool => 'group.builder.save' === ($row['action_name'] ?? null)));
		self::assertSame(1, json_decode((string) $saveAudits[0]['metadata'], true, 8, JSON_THROW_ON_ERROR)['retirement_count']);

		$result = Group_Builder::push(
			array(
				'expectedVersion' => 1,
				'confirm' => true,
				'applyRetirements' => true,
			)
		);

		self::assertSame(1, $result['moved']);
		self::assertSame(0, $result['leadershipUpdated']);
		self::assertSame(1, $result['groupsRetired']);
		self::assertSame(array(1), array_column($result['plan']['groups'], 'id'));
		self::assertSame(1, (int) $this->db->participants['cam']['group_id']);
		self::assertSame(0, (int) $this->db->groups[1]['active']);
		self::assertNull($this->db->groups[1]['primary_participant_id']);
		self::assertNull($this->db->groups[1]['assistant_participant_id']);
		self::assertNull($this->db->groups[1]['deleted_at']);
		self::assertNull($this->db->groups[1]['merged_into_group_id']);
		self::assertSame(2, (int) $this->db->groups[1]['display_order']);
		self::assertSame('South', $this->db->groups[1]['label']);
		self::assertSame(2, (int) $this->db->reports['r-south']['group_id']);
		self::assertSame(2, (int) $this->db->assignments['a-south']['group_id']);
		self::assertSame(1, (int) $this->db->emergencyInvites['invite-south']['disabled']);
		self::assertNotNull($this->db->emergencyInvites['invite-south']['revoked_at']);
		self::assertArrayNotHasKey('session-south', $this->db->publicSessions);
		$sourceScopes = array_values(array_filter($this->db->scopeRows, static fn (array $row): bool => 2 === (int) $row['group_id']));
		self::assertNotNull($sourceScopes[0]['revoked_at']);
		self::assertSame(array(), $this->db->plans);
		self::assertContains('group.deactivate', array_column($this->db->auditRows, 'action_name'));
		$pushAudits = array_values(array_filter($this->db->auditRows, static fn (array $row): bool => 'group.builder.push' === ($row['action_name'] ?? null)));
		self::assertSame(1, json_decode((string) $pushAudits[0]['metadata'], true, 8, JSON_THROW_ON_ERROR)['retirement_count']);
		self::assertContains(
			array('user_id' => $actorId, 'method' => 'destroy_others', 'token' => 'group-builder-session'),
			$GLOBALS['clm_test_session_destructions']
		);
		self::assertContains(
			array('user_id' => $otherUserId, 'method' => 'destroy_all'),
			$GLOBALS['clm_test_session_destructions']
		);
		self::assertArrayHasKey('group-builder-session', $GLOBALS['clm_test_sessions'][$actorId]);
		self::assertArrayNotHasKey('other-session', $GLOBALS['clm_test_sessions'][$actorId]);
		self::assertSame(array(), $GLOBALS['clm_test_sessions'][$otherUserId]);
		self::assertFalse((bool) array_filter($this->db->queries, static fn (string $query): bool => str_contains($query, 'wp_clm_field_service_reports') && str_contains($query, 'UPDATE')));
		self::assertFalse((bool) array_filter($this->db->queries, static fn (string $query): bool => str_contains($query, 'wp_clm_assignments') && str_contains($query, 'UPDATE')));
	}

	public function test_retirement_requires_access_to_stage_and_explicit_fresh_confirmation_to_push(): void {
		try {
			$this->savePlan(
				array(
					'expectedVersion' => 0,
					'assignments' => array('ann' => 1, 'ben' => 1),
					'retiredGroupIds' => array(2),
				)
			);
			self::fail('Expected access management to be required before staging a retirement.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertSame(array(), $this->db->plans);

		$this->grantManageAccess();
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1),
				'retiredGroupIds' => array(2),
			)
		);
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected the retirement-specific confirmation to be required.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_retirement_confirmation_required', $error->error_code());
		}

		$this->revokeManageAccess();
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyRetirements' => true));
			self::fail('Expected freshly revoked access management to block retirement.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertSame(1, (int) $this->db->groups[1]['active']);
		self::assertCount(1, $this->db->plans);
	}

	public function test_retirement_rejects_a_nonempty_group_and_the_last_active_group(): void {
		$this->grantManageAccess();
		try {
			$this->savePlan(
				array(
					'expectedVersion' => 0,
					'assignments' => array('ann' => 1, 'ben' => 1),
					'retiredGroupIds' => array(1),
				)
			);
			self::fail('Expected a proposed nonempty group to be retained.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_retirement_not_empty', $error->error_code());
		}

		try {
			$this->savePlan(
				array(
					'expectedVersion' => 0,
					'assignments' => array('ann' => 1, 'ben' => 1),
					'retiredGroupIds' => array(1, 2),
				)
			);
			self::fail('Expected the final active topology to be retained.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_last_group', $error->error_code());
		}
		self::assertSame(array(), $this->db->plans);
	}

	public function test_future_participant_blocks_retirement_at_the_locked_push_boundary(): void {
		$this->grantManageAccess();
		$this->db->participants['future'] = $this->person('future', 'Future', 'South', 2);
		$this->db->participants['future']['join_date'] = '2099-01-01';
		$saved = $this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1),
				'retiredGroupIds' => array(2),
			)
		);
		self::assertNotContains('future', array_column($saved['participants'], 'id'));

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyRetirements' => true));
			self::fail('Expected a future nondeparted participant to block retirement.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_retirement_not_empty', $error->error_code());
		}
		self::assertSame(2, (int) $this->db->participants['future']['group_id']);
		self::assertSame(1, (int) $this->db->groups[1]['active']);
		self::assertCount(1, $this->db->plans);
	}

	public function test_departed_participant_blocks_retirement_before_group_access_is_revoked(): void {
		$this->grantManageAccess();
		$this->db->participants['departed'] = $this->person('departed', 'Former', 'Publisher', 2);
		$this->db->participants['departed']['active'] = 0;
		$this->db->participants['departed']['leave_date'] = '2026-07-31';
		$saved = $this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1),
				'retiredGroupIds' => array(2),
			)
		);
		self::assertNotContains('departed', array_column($saved['participants'], 'id'));

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyRetirements' => true));
			self::fail('Expected a departed participant record to block group retirement.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_retirement_not_empty', $error->error_code());
			self::assertStringContainsString('departed participant record', $error->getMessage());
		}
		self::assertSame(2, (int) $this->db->participants['departed']['group_id']);
		self::assertSame(1, (int) $this->db->groups[1]['active']);
		self::assertNull($this->db->scopeRows[1]['revoked_at']);
		self::assertCount(1, $this->db->plans);
	}

	public function test_territory_responsibility_blocks_retirement_and_rolls_back_planned_membership(): void {
		$this->grantManageAccess();
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'South', 2);
		$this->db->territories[] = array('id' => 'territory-south', 'allocation_group_id' => 2);
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
				'retiredGroupIds' => array(2),
			)
		);

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyRetirements' => true));
			self::fail('Expected territory allocation responsibility to block retirement.');
		} catch (Domain_Error $error) {
			self::assertSame('group_not_empty', $error->error_code());
		}
		self::assertSame(2, (int) $this->db->participants['cam']['group_id']);
		self::assertSame(1, (int) $this->db->groups[1]['active']);
		self::assertNull($this->db->scopeRows[1]['revoked_at']);
		self::assertCount(1, $this->db->plans);
	}

	public function test_retirement_audit_failure_rolls_back_membership_group_access_and_draft(): void {
		$this->grantManageAccess();
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'South', 2, true);
		$this->db->groups[1]['primary_participant_id'] = 'cam';
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
				'retiredGroupIds' => array(2),
			)
		);
		$this->db->failAudit = true;

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyRetirements' => true));
			self::fail('Expected the mandatory retirement audit failure to roll back the push.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit', strtolower($error->getMessage()));
		}
		self::assertSame(2, (int) $this->db->participants['cam']['group_id']);
		self::assertSame(1, (int) $this->db->groups[1]['active']);
		self::assertSame('cam', $this->db->groups[1]['primary_participant_id']);
		self::assertNull($this->db->scopeRows[1]['revoked_at']);
		self::assertCount(1, $this->db->plans);
		self::assertNotContains('group.deactivate', array_column($this->db->auditRows, 'action_name'));
	}

	public function test_short_scope_revocation_rolls_back_the_complete_retirement_push(): void {
		$this->grantManageAccess();
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'South', 2, true);
		$this->db->groups[1]['primary_participant_id'] = 'cam';
		$this->db->scopeRows[] = array('user_id' => 99, 'group_id' => 2, 'revoked_at' => null);
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
				'retiredGroupIds' => array(2),
			)
		);
		$this->db->shortScopeRevocation = true;

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyRetirements' => true));
			self::fail('Expected a short group-scope revocation to reject the retirement.');
		} catch (RuntimeException $error) {
			self::assertSame('Retiring group scopes changed while they were being revoked.', $error->getMessage());
		}

		self::assertSame(2, (int) $this->db->participants['cam']['group_id']);
		self::assertSame(1, (int) $this->db->groups[1]['active']);
		self::assertSame('cam', $this->db->groups[1]['primary_participant_id']);
		$sourceScopes = array_values(array_filter($this->db->scopeRows, static fn (array $row): bool => 2 === (int) $row['group_id']));
		self::assertCount(2, $sourceScopes);
		self::assertSame(array(null, null), array_column($sourceScopes, 'revoked_at'));
		self::assertCount(1, $this->db->plans);
		self::assertNotContains('group.deactivate', array_column($this->db->auditRows, 'action_name'));
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_membership_only_save_preserves_staged_retirement_and_cannot_clear_it(): void {
		$this->grantManageAccess();
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1),
				'retiredGroupIds' => array(2),
			)
		);
		$this->revokeManageAccess();

		$preserved = $this->savePlan(
			array(
				'expectedVersion' => 1,
				'assignments' => array('ann' => 1, 'ben' => 1),
			)
		);
		self::assertSame(array(2), $preserved['retiredGroupIds']);
		self::assertSame(array(2), $this->storedPayload()['retiredGroupIds']);

		try {
			$this->savePlan(
				array(
					'expectedVersion' => 2,
					'assignments' => array('ann' => 1, 'ben' => 1),
					'retiredGroupIds' => array(),
				)
			);
			self::fail('Expected a membership-only editor to be unable to clear retirement.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertSame(2, (int) $this->db->plans[0]['version']);
		self::assertSame(array(2), $this->storedPayload()['retiredGroupIds']);
	}

	public function test_push_rolls_back_when_a_locked_participant_is_not_updated_exactly_once(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));
		$this->db->forceZeroUpdateTable = 'clm_participants';

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected a zero-row membership write to fail closed.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('participant group', strtolower($error->getMessage()));
		}
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
		self::assertCount(1, $this->db->plans);
	}

	public function test_push_refuses_to_move_a_current_group_overseer(): void {
		$this->db->groups[0]['primary_participant_id'] = 'ann';
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected a group-overseer move to fail closed.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_primary', $error->error_code());
		}
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
	}

	public function test_push_refuses_leadership_referenced_by_an_inactive_nonretired_group(): void {
		$inactive = $this->group(3, 'inactive', 'Inactive');
		$inactive['active'] = 0;
		$inactive['assistant_participant_id'] = 'ann';
		$this->db->groups[] = $inactive;
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected an inactive group assistant reference to block the move.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_assistant', $error->error_code());
		}
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
	}

	public function test_incoming_ministerial_servant_is_moved_and_appointed_atomically(): void {
		$this->grantManageAccess();
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'Servant', 1);
		$this->db->participants['cam']['is_ministerial_servant'] = 1;
		$saved = $this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 2),
				'leadership' => $this->leadership(array(2 => array('assistantParticipantId' => 'cam'))),
			)
		);

		self::assertSame('cam', $saved['groups'][1]['proposedAssistantParticipantId']);
		self::assertSame(1, $saved['pendingLeadershipChanges']);
		self::assertFalse($saved['hasLeadershipIssues']);
		$saveAudits = array_values(array_filter($this->db->auditRows, static fn (array $row): bool => 'group.builder.save' === ($row['action_name'] ?? null)));
		self::assertSame(1, json_decode((string) $saveAudits[0]['metadata'], true, 8, JSON_THROW_ON_ERROR)['leadership_count']);
		$result = Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));

		self::assertSame(1, $result['moved']);
		self::assertSame(1, $result['leadershipUpdated']);
		self::assertSame(2, (int) $this->db->participants['cam']['group_id']);
		self::assertSame('cam', $this->db->groups[1]['assistant_participant_id']);
		self::assertSame('cam', $result['plan']['groups'][1]['assistantParticipantId']);
		self::assertSame('cam', $result['plan']['groups'][1]['proposedAssistantParticipantId']);
		self::assertContains('group.update', array_column($this->db->auditRows, 'action_name'));
		$pushAudits = array_values(array_filter($this->db->auditRows, static fn (array $row): bool => 'group.builder.push' === ($row['action_name'] ?? null)));
		self::assertSame(1, json_decode((string) $pushAudits[0]['metadata'], true, 8, JSON_THROW_ON_ERROR)['leadership_count']);
	}

	public function test_outgoing_leader_can_be_replaced_or_cleared_in_the_atomic_plan(): void {
		$this->grantManageAccess();
		$this->db->groups[0]['primary_participant_id'] = 'ann';
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'Replacement', 1);
		$this->db->participants['cam']['is_ministerial_servant'] = 1;
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 2, 'ben' => 1, 'cam' => 1),
				'leadership' => $this->leadership(array(1 => array('overseerParticipantId' => 'cam'))),
			)
		);
		$result = Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));

		self::assertSame(2, (int) $this->db->participants['ann']['group_id']);
		self::assertSame('cam', $this->db->groups[0]['primary_participant_id']);
		self::assertSame(1, $result['leadershipUpdated']);
		// Who lost and who gained the role is audited, as for a change made on the Groups screen.
		self::assertSame(
			array(
				array('ann', array('assigned' => false, 'leaderRole' => 'overseer', 'source' => 'group_builder')),
				array('cam', array('assigned' => true, 'leaderRole' => 'overseer', 'source' => 'group_builder')),
			),
			$this->leaderAudits()
		);

		$this->db->groups[0]['assistant_participant_id'] = 'cam';
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 2, 'ben' => 1, 'cam' => 2),
				'leadership' => $this->leadership(
					array(
						1 => array('overseerParticipantId' => null, 'assistantParticipantId' => null),
						2 => array(),
					)
				),
			)
		);
		Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));
		self::assertNull($this->db->groups[0]['assistant_participant_id']);
		self::assertSame(2, (int) $this->db->participants['cam']['group_id']);
		self::assertSame(
			array(
				array('cam', array('assigned' => false, 'leaderRole' => 'overseer', 'source' => 'group_builder')),
				array('cam', array('assigned' => false, 'leaderRole' => 'assistant', 'source' => 'group_builder')),
			),
			array_slice($this->leaderAudits(), 2)
		);
	}

	/** @return list<array{0:string,1:array<string,mixed>}> participant.group_leader_changed events: participant, metadata. */
	private function leaderAudits(): array {
		$out = array();
		foreach ($this->db->auditRows as $row) {
			if ('participant.group_leader_changed' === ($row['action_name'] ?? null)) {
				self::assertSame('participant', $row['object_type']);
				self::assertSame(1, (int) $row['actor_group_id']);
				$out[] = array((string) $row['object_id'], json_decode((string) $row['metadata'], true, 8, JSON_THROW_ON_ERROR));
			}
		}
		return $out;
	}

	public function test_leadership_only_push_requires_explicit_confirmation_and_fresh_access(): void {
		$this->grantManageAccess();
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1),
				'leadership' => $this->leadership(array(1 => array('overseerParticipantId' => 'ann'))),
			)
		);
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected leadership application to require explicit confirmation.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_leadership_confirmation_required', $error->error_code());
		}

		$this->revokeManageAccess();
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));
			self::fail('Expected freshly revoked access management to block leadership application.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertNull($this->db->groups[0]['primary_participant_id']);
		self::assertCount(1, $this->db->plans);

		$this->grantManageAccess();
		$result = Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));
		self::assertSame(0, $result['moved']);
		self::assertSame(1, $result['leadershipUpdated']);
		self::assertSame('ann', $this->db->groups[0]['primary_participant_id']);
	}

	public function test_membership_only_save_preserves_trusted_staged_leadership_without_access_capability(): void {
		$this->grantManageAccess();
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1),
				'leadership' => $this->leadership(array(1 => array('overseerParticipantId' => 'ann'))),
			)
		);
		$this->revokeManageAccess();

		$preserved = $this->savePlan(
			array(
				'expectedVersion' => 1,
				'assignments' => array('ann' => 1, 'ben' => 2),
			)
		);
		self::assertSame('ann', $preserved['groups'][0]['proposedOverseerParticipantId']);
		$payload = $this->storedPayload();
		self::assertSame('ann', $payload['leadership'][0]['overseerParticipantId']);
		$same = $this->savePlan(
			array(
				'expectedVersion' => 2,
				'assignments' => array('ann' => 1, 'ben' => 2),
				'leadership' => $this->leadership(array(1 => array('overseerParticipantId' => 'ann'))),
			)
		);
		self::assertSame(3, $same['version']);

		try {
			$this->savePlan(
				array(
					'expectedVersion' => 3,
					'assignments' => array('ann' => 1, 'ben' => 2),
					'leadership' => $this->leadership(),
				)
			);
			self::fail('Expected a lower-privilege leadership overwrite to be refused.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertSame('ann', $this->storedPayload()['leadership'][0]['overseerParticipantId']);
	}

	public function test_membership_only_manager_cannot_resolve_a_divergent_leadership_conflict(): void {
		$this->grantManageAccess();
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'Servant', 1);
		$this->db->participants['cam']['is_ministerial_servant'] = 1;
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
				'leadership' => $this->leadership(array(1 => array('overseerParticipantId' => 'ann'))),
			)
		);
		$this->db->groups[0]['primary_participant_id'] = 'cam';
		$this->revokeManageAccess();

		try {
			$this->savePlan(
				array(
					'expectedVersion' => 1,
					'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
				)
			);
			self::fail('Expected a membership-only manager to be unable to resolve a leadership conflict.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertSame(1, (int) $this->db->plans[0]['version']);
		self::assertNull($this->storedPayload()['baseLeadership'][0]['overseerParticipantId']);
		self::assertSame('ann', $this->storedPayload()['leadership'][0]['overseerParticipantId']);

		$this->grantManageAccess();
		$resolved = $this->savePlan(
			array(
				'expectedVersion' => 1,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
			)
		);
		self::assertFalse($resolved['hasConflicts']);
		self::assertSame('ann', $resolved['groups'][0]['proposedOverseerParticipantId']);
	}

	public function test_role_level_three_way_leadership_conflict_blocks_push_until_rebased(): void {
		$this->grantManageAccess();
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'Servant', 1);
		$this->db->participants['cam']['is_ministerial_servant'] = 1;
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
				'leadership' => $this->leadership(array(1 => array('overseerParticipantId' => 'ann'))),
			)
		);
		$this->db->groups[0]['primary_participant_id'] = 'cam';

		$conflicted = Group_Builder::get();
		self::assertTrue($conflicted['hasConflicts']);
		$conflict = array_values(array_filter($conflicted['conflicts'], static fn (array $row): bool => 'leadership_changed' === $row['type']))[0];
		self::assertSame(1, $conflict['groupId']);
		self::assertSame('overseer', $conflict['role']);
		self::assertNull($conflict['baseParticipantId']);
		self::assertSame('cam', $conflict['liveParticipantId']);
		self::assertSame('ann', $conflict['proposedParticipantId']);
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));
			self::fail('Expected divergent live leadership to block the push.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_conflict', $error->error_code());
		}

		$rebased = $this->savePlan(
			array(
				'expectedVersion' => 1,
				'assignments' => array('ann' => 1, 'ben' => 1, 'cam' => 1),
				'leadership' => $this->leadership(array(1 => array('overseerParticipantId' => 'ann'))),
			)
		);
		self::assertFalse($rebased['hasConflicts']);
		self::assertSame('ann', $rebased['groups'][0]['proposedOverseerParticipantId']);
	}

	public function test_invalid_leadership_states_are_visible_in_drafts_and_block_push(): void {
		$this->grantManageAccess();
		$userId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->db->groups[] = $this->group(3, 'east', 'East');
		$this->db->scopeRows[] = array('user_id' => $userId, 'group_id' => 3, 'revoked_at' => null);
		$this->db->participants['ann']['active'] = 0;
		$departed = $this->person('departed', 'Dana', 'Departed', 1);
		$departed['is_ministerial_servant'] = 1;
		$departed['leave_date'] = '2026-08-24';
		$this->db->participants['departed'] = $departed;
		$saved = $this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1),
				'leadership' => $this->leadership(
					array(
						1 => array('overseerParticipantId' => 'ann', 'assistantParticipantId' => 'ann'),
						2 => array('overseerParticipantId' => 'ben', 'assistantParticipantId' => 'departed'),
						3 => array('overseerParticipantId' => 'missing-person'),
					)
				),
			)
		);
		self::assertTrue($saved['hasLeadershipIssues']);
		$types = array_column($saved['leadershipIssues'], 'type');
		self::assertContains('duplicate_group_leadership', $types);
		self::assertContains('leadership_participant_inactive', $types);
		self::assertContains('leadership_participant_unappointed', $types);
		self::assertContains('leadership_participant_wrong_group', $types);
		self::assertContains('leadership_participant_departed', $types);
		self::assertContains('leadership_participant_missing', $types);

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));
			self::fail('Expected invalid staged leadership to block the push.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_group_leadership', $error->error_code());
		}
		self::assertCount(1, $this->db->plans);
	}

	public function test_unavailable_leadership_lookup_is_bounded_before_query_construction(): void {
		$ids = array_map(static fn (int $index): string => 'missing-' . $index, range(1, 5001));
		$queriesBefore = count($this->db->queries);
		$method = new ReflectionMethod(Group_Builder::class, 'unavailable_leadership_participants');

		try {
			$method->invoke(null, $ids);
			self::fail('Expected an oversized unavailable-leadership lookup to fail before querying.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('safety limit', $error->getMessage());
		}
		self::assertCount($queriesBefore, $this->db->queries);
	}

	public function test_leadership_group_write_and_audit_failures_roll_back_membership_and_keep_draft(): void {
		$this->grantManageAccess();
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 2, 'ben' => 1),
				'leadership' => $this->leadership(array(2 => array('overseerParticipantId' => 'ann'))),
			)
		);

		$this->db->forceZeroUpdateTable = 'clm_groups';
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));
			self::fail('Expected a zero-row group write to roll back the push.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('leadership', strtolower($error->getMessage()));
		}
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
		self::assertNull($this->db->groups[1]['primary_participant_id']);
		self::assertCount(1, $this->db->plans);

		$this->db->forceZeroUpdateTable = null;
		$this->db->failAudit = true;
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true, 'applyLeadership' => true));
			self::fail('Expected a mandatory group audit failure to roll back the push.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit', strtolower($error->getMessage()));
		}
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
		self::assertNull($this->db->groups[1]['primary_participant_id']);
		self::assertCount(1, $this->db->plans);
	}

	public function test_live_revision_changes_with_leadership_and_eligibility_state(): void {
		$initial = Group_Builder::get()['liveRevision'];
		$this->db->groups[0]['primary_participant_id'] = 'ann';
		$leadershipRevision = Group_Builder::get()['liveRevision'];
		self::assertNotSame($initial, $leadershipRevision);

		$this->db->participants['ann']['is_elder'] = 0;
		$appointmentRevision = Group_Builder::get()['liveRevision'];
		self::assertNotSame($leadershipRevision, $appointmentRevision);

		$this->db->participants['ann']['active'] = 0;
		self::assertNotSame($appointmentRevision, Group_Builder::get()['liveRevision']);
	}

	public function test_v2_draft_defaults_to_no_retirements_and_upgrades_without_losing_leadership(): void {
		$this->db->groups[0]['primary_participant_id'] = 'ann';
		$this->storeLegacyV2Draft(array('ann' => 1, 'ben' => 1));

		$loaded = Group_Builder::get();
		self::assertSame(array(), $loaded['retiredGroupIds']);
		self::assertSame(0, $loaded['pendingRetirements']);
		self::assertSame('ann', $loaded['groups'][0]['proposedOverseerParticipantId']);

		$this->savePlan(array('expectedVersion' => 1, 'assignments' => array('ann' => 1, 'ben' => 1)));
		$payload = $this->storedPayload();
		self::assertSame(3, $payload['formatVersion']);
		self::assertSame(array(), $payload['retiredGroupIds']);
		self::assertSame('ann', $payload['leadership'][0]['overseerParticipantId']);
	}

	public function test_v1_draft_seeds_live_leadership_blocks_old_leader_move_and_upgrades_on_save(): void {
		$this->db->groups[0]['primary_participant_id'] = 'ann';
		$this->storeLegacyV1Draft(array('ann' => 2, 'ben' => 1));
		$loaded = Group_Builder::get();
		self::assertSame('ann', $loaded['groups'][0]['proposedOverseerParticipantId']);
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected the v1 draft to retain the old moving-leader guard.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_is_group_primary', $error->error_code());
		}

		$this->savePlan(array('expectedVersion' => 1, 'assignments' => array('ann' => 1, 'ben' => 1)));
		$payload = $this->storedPayload();
		self::assertSame(3, $payload['formatVersion']);
		self::assertSame('ann', $payload['baseLeadership'][0]['overseerParticipantId']);
		self::assertSame('ann', $payload['leadership'][0]['overseerParticipantId']);
		self::assertSame(array(), $payload['retiredGroupIds']);
	}

	public function test_push_requires_a_linked_account_to_have_the_target_group_scope(): void {
		$this->db->userLinks[] = array('participant_id' => 'ann', 'wp_user_id' => 42);
		$this->db->scopeRows[] = array('user_id' => 42, 'group_id' => 1, 'revoked_at' => null);
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected the linked account scope mismatch to block the move.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_link_scope', $error->error_code());
		}
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);

		$this->db->scopeRows[] = array('user_id' => 42, 'group_id' => 2, 'revoked_at' => null);
		self::assertSame(1, Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true))['moved']);
		self::assertSame(2, (int) $this->db->participants['ann']['group_id']);
	}

	public function test_push_refuses_a_split_emergency_household_and_moves_a_whole_household(): void {
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'Lee', 1);
		$this->db->families['fam-1'] = array(
			'id' => 'fam-1',
			'group_id' => 1,
			'notes' => null,
			'private_payload_encrypted' => Security::encrypt_json(array('notes' => 'household'), 'emergency.family', 'fam-1', 1),
			'private_payload_key_id' => 'old-key',
		);
		$this->db->familyMembers = array(
			array('id' => 'm-ann', 'family_id' => 'fam-1', 'participant_id' => 'ann'),
			array('id' => 'm-cam', 'family_id' => 'fam-1', 'participant_id' => 'cam'),
		);
		$this->db->emergencyInvites['invite-1'] = array(
			'id' => 'invite-1',
			'family_id' => 'fam-1',
			'group_id' => 1,
			'disabled' => 0,
			'revoked_at' => null,
			'updated_at' => '2026-08-01 00:00:00',
		);
		$this->db->emergencyRecords['record-1'] = array(
			'id' => 'record-1',
			'family_id' => 'fam-1',
			'group_id' => 1,
			'encrypted_payload' => Security::encrypt_json(array('contacts' => array('A')), 'emergency_record', 'record-1', 1),
			'key_id' => 'old-key',
			'updated_at' => '2026-08-01 00:00:00',
		);
		$this->db->deletionRequests['request-1'] = array(
			'id' => 'request-1',
			'family_id' => null,
			'record_id' => 'record-1',
			'group_id' => 1,
			'encrypted_payload' => Security::encrypt_json(array('reason' => 'private'), 'emergency_deletion_request', 'request-1', 1),
			'key_id' => 'old-key',
		);
		$this->db->deletionRequests['request-2'] = array(
			'id' => 'request-2',
			'family_id' => 'fam-1',
			'record_id' => 'record-1',
			'group_id' => 1,
			'encrypted_payload' => Security::encrypt_json(array('reason' => 'duplicate-path'), 'emergency_deletion_request', 'request-2', 1),
			'key_id' => 'old-key',
		);
		$this->db->deletionRequests['request-3'] = array(
			'id' => 'request-3',
			'family_id' => 'fam-1',
			'record_id' => 'already-deleted-record',
			'group_id' => 1,
			'encrypted_payload' => Security::encrypt_json(array('reason' => 'resolved'), 'emergency_deletion_request', 'request-3', 1),
			'key_id' => 'old-key',
		);
		$this->db->deletionRequests['request-4'] = array(
			'id' => 'request-4',
			'family_id' => null,
			'record_id' => 'deleted-imported-record',
			'group_id' => 1,
			'encrypted_payload' => Security::encrypt_json(array('reason' => 'orphaned-import'), 'emergency_deletion_request', 'request-4', 1),
			'key_id' => 'old-key',
		);
		$this->db->publicSessions['session-1'] = array(
			'id' => 'session-1',
			'target_id' => 'fam-1',
			'group_id' => 1,
			'purpose' => 'emergency',
		);
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1, 'cam' => 1)));
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected a split household to fail closed.');
		} catch (Domain_Error $error) {
			self::assertSame('emergency_family_split', $error->error_code());
		}
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);

		$this->savePlan(array('expectedVersion' => 1, 'assignments' => array('ann' => 2, 'ben' => 1, 'cam' => 2)));
		$this->db->queries = array();
		$result = Group_Builder::push(array('expectedVersion' => 2, 'confirm' => true));
		self::assertSame(2, $result['moved']);
		self::assertSame(2, (int) $this->db->families['fam-1']['group_id']);
		self::assertSame(
			array('notes' => 'household'),
			Security::decrypt_json((string) $this->db->families['fam-1']['private_payload_encrypted'], 'emergency.family', 'fam-1', 2)
		);
		self::assertSame(2, (int) $this->db->emergencyInvites['invite-1']['group_id']);
		self::assertSame(1, (int) $this->db->emergencyInvites['invite-1']['disabled']);
		self::assertNotNull($this->db->emergencyInvites['invite-1']['revoked_at']);
		self::assertSame(array(), $this->db->publicSessions);
		self::assertSame(2, (int) $this->db->emergencyRecords['record-1']['group_id']);
		self::assertSame(
			'2026-08-01 00:00:00',
			$this->db->emergencyRecords['record-1']['updated_at'],
			'A move is no answer of the family to an emergency information request.'
		);
		self::assertSame(
			array('contacts' => array('A')),
			Security::decrypt_json((string) $this->db->emergencyRecords['record-1']['encrypted_payload'], 'emergency_record', 'record-1', 2)
		);
		self::assertSame(2, (int) $this->db->deletionRequests['request-1']['group_id']);
		self::assertSame(
			array('reason' => 'private'),
			Security::decrypt_json((string) $this->db->deletionRequests['request-1']['encrypted_payload'], 'emergency_deletion_request', 'request-1', 2)
		);
		self::assertSame(2, (int) $this->db->deletionRequests['request-2']['group_id']);
		self::assertSame(
			array('reason' => 'duplicate-path'),
			Security::decrypt_json((string) $this->db->deletionRequests['request-2']['encrypted_payload'], 'emergency_deletion_request', 'request-2', 2)
		);
		self::assertSame(2, (int) $this->db->deletionRequests['request-3']['group_id']);
		self::assertSame(
			array('reason' => 'resolved'),
			Security::decrypt_json((string) $this->db->deletionRequests['request-3']['encrypted_payload'], 'emergency_deletion_request', 'request-3', 2)
		);
		self::assertSame(1, (int) $this->db->deletionRequests['request-4']['group_id']);
		self::assertSame(
			array('reason' => 'orphaned-import'),
			Security::decrypt_json((string) $this->db->deletionRequests['request-4']['encrypted_payload'], 'emergency_deletion_request', 'request-4', 1)
		);
		self::assertContains('emergency.family.group_builder_move', array_column($this->db->auditRows, 'action_name'));
		self::assertLessThan($this->firstLockQueryIndex('wp_clm_emergency_families'), $this->firstLockQueryIndex('wp_clm_emergency_invites'));
		self::assertLessThan($this->firstLockQueryIndex('wp_clm_groups'), $this->firstLockQueryIndex('wp_clm_emergency_families'));
		self::assertLessThan($this->firstLockQueryIndex('wp_clm_participants'), $this->firstLockQueryIndex('wp_clm_groups'));
		self::assertLessThan($this->firstLockQueryIndex('wp_clm_emergency_records'), $this->firstLockQueryIndex('wp_clm_emergency_deletion_requests'));
	}

	public function test_whole_household_move_requires_emergency_access_to_both_groups(): void {
		$this->db->participants['cam'] = $this->person('cam', 'Cam', 'Lee', 1);
		$this->db->families['fam-1'] = array(
			'id' => 'fam-1',
			'group_id' => 1,
			'notes' => 'legacy',
			'private_payload_encrypted' => null,
			'private_payload_key_id' => null,
		);
		$this->db->familyMembers = array(
			array('id' => 'm-ann', 'family_id' => 'fam-1', 'participant_id' => 'ann'),
			array('id' => 'm-cam', 'family_id' => 'fam-1', 'participant_id' => 'cam'),
		);
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1, 'cam' => 2)));
		$user = $GLOBALS['clm_test_users'][(int) $GLOBALS['clm_test_current_user_id']];
		$user->remove_cap(Capabilities::MANAGE_EMERGENCY);

		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected emergency authorization to be required for a household move.');
		} catch (Domain_Error $error) {
			self::assertSame('group_forbidden', $error->error_code());
		}
		self::assertSame(1, (int) $this->db->families['fam-1']['group_id']);
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
		self::assertCount(1, $this->db->plans);
	}

	public function test_partial_scope_cannot_open_the_builder(): void {
		$this->db->scopeRows = array(
			array('user_id' => (int) $GLOBALS['clm_test_current_user_id'], 'group_id' => 1, 'revoked_at' => null),
		);
		$this->resetLocks();

		try {
			Group_Builder::get();
			self::fail('Expected partial group scope to be refused.');
		} catch (Domain_Error $error) {
			self::assertSame('congregation_scope_required', $error->error_code());
		}
	}

	public function test_balance_warns_when_a_nonempty_group_has_no_active_elder(): void {
		$this->db->participants['ann']['active'] = 0;
		$plan = Group_Builder::get();
		$north = $plan['analysis']['groups'][0];

		self::assertSame(1, $north['elders']);
		self::assertSame(0, $north['activeElders']);
		self::assertContains('noActiveElder', $north['warnings']);
	}

	public function test_builder_keeps_inactive_current_members_but_excludes_recorded_departures_and_future_members(): void {
		$hadNow = array_key_exists('clm_test_now', $GLOBALS);
		$originalNow = $GLOBALS['clm_test_now'] ?? null;
		$GLOBALS['clm_test_now'] = '2026-08-24 12:00:00';
		$inactive = $this->person('inactive-current', 'Ian', 'Current', 1);
		$inactive['active'] = 0;
		$departed = $this->person('departed', 'Dana', 'Departed', 1);
		$departed['active'] = 0;
		$departed['leave_date'] = '2026-08-23';
		$scheduledDeparture = $this->person('scheduled-departure', 'Sally', 'Leaving', 1);
		$scheduledDeparture['leave_date'] = '2026-08-31';
		$future = $this->person('future', 'Freya', 'Future', 1);
		$future['join_date'] = '2026-08-25';
		$this->db->participants['inactive-current'] = $inactive;
		$this->db->participants['departed'] = $departed;
		$this->db->participants['scheduled-departure'] = $scheduledDeparture;
		$this->db->participants['future'] = $future;

		try {
			$plan = Group_Builder::get();
			$ids = array_column($plan['participants'], 'id');
			self::assertContains('inactive-current', $ids);
			self::assertNotContains('departed', $ids);
			self::assertNotContains('scheduled-departure', $ids);
			self::assertNotContains('future', $ids);
			$queryText = implode("\n", $this->db->queries);
			self::assertStringContainsString('join_date IS NULL OR join_date <=', $queryText);
			self::assertStringContainsString('leave_date IS NULL', $queryText);
			self::assertStringNotContainsString('leave_date >=', $queryText);
		} finally {
			if ($hadNow) {
				$GLOBALS['clm_test_now'] = $originalNow;
			} else {
				unset($GLOBALS['clm_test_now']);
			}
		}
	}

	public function test_future_departure_blocks_a_stale_planned_move_until_the_draft_is_rebased(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));
		$this->db->participants['ann']['leave_date'] = '2030-12-31';

		$conflicted = Group_Builder::get();
		self::assertTrue($conflicted['hasConflicts']);
		self::assertSame('participant_removed', $conflicted['conflicts'][0]['type']);
		self::assertSame('ann', $conflicted['conflicts'][0]['participantId']);
		self::assertNotContains('ann', array_column($conflicted['participants'], 'id'));

		$queriesBeforePush = count($this->db->queries);
		try {
			Group_Builder::push(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected a recorded departure to block its stale planned move.');
		} catch (Domain_Error $error) {
			self::assertSame('group_builder_conflict', $error->error_code());
		}
		$lockedParticipantQueries = array_values(array_filter(
			array_slice($this->db->queries, $queriesBeforePush),
			static fn (string $query): bool => str_contains($query, 'FROM `wp_clm_participants`') && str_contains($query, 'FOR UPDATE')
		));
		self::assertNotEmpty($lockedParticipantQueries);
		self::assertStringContainsString('AND leave_date IS NULL ', $lockedParticipantQueries[0]);
		self::assertStringNotContainsString('leave_date >=', $lockedParticipantQueries[0]);
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
		self::assertCount(1, $this->db->plans);

		$rebased = $this->savePlan(array('expectedVersion' => 1, 'assignments' => array('ben' => 1)));
		self::assertFalse($rebased['hasConflicts']);
		self::assertNotContains('ann', array_column($rebased['participants'], 'id'));
		$stored = $this->db->plans[0];
		$payload = Security::decrypt_json((string) $stored['payload_encrypted'], 'group.builder.plan', (string) $stored['public_id'], null);
		self::assertSame(array('ben' => 1), $payload['baseAssignments']);
		self::assertSame(array('ben' => 1), $payload['assignments']);

		self::assertSame(0, Group_Builder::push(array('expectedVersion' => 2, 'confirm' => true))['moved']);
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
	}

	public function test_discard_removes_the_draft_and_leaves_live_groups_in_place(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));
		$discarded = Group_Builder::discard(array('expectedVersion' => 1, 'confirm' => true));

		self::assertFalse($discarded['hasDraft']);
		self::assertSame(1, $this->proposed('ann', $discarded));
		self::assertSame(1, (int) $this->db->participants['ann']['group_id']);
		self::assertSame(array(), $this->db->plans);
		self::assertSame('group.builder.discard', $this->lastAudit());
	}

	public function test_discard_requires_confirmation_and_the_current_draft_version(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));
		foreach (
			array(
				array('expectedVersion' => 1, 'confirm' => false, 'code' => 'group_builder_confirmation_required'),
				array('expectedVersion' => 0, 'confirm' => true, 'code' => 'group_builder_conflict'),
			) as $case
		) {
			try {
				Group_Builder::discard(array('expectedVersion' => $case['expectedVersion'], 'confirm' => $case['confirm']));
				self::fail('Expected the unsafe discard request to fail closed.');
			} catch (Domain_Error $error) {
				self::assertSame($case['code'], $error->error_code());
			}
			self::assertCount(1, $this->db->plans);
		}
		self::assertFalse(Group_Builder::discard(array('expectedVersion' => 1, 'confirm' => true))['hasDraft']);
	}

	public function test_membership_manager_cannot_discard_staged_retirement_or_leadership_changes(): void {
		$this->grantManageAccess();
		$this->savePlan(
			array(
				'expectedVersion' => 0,
				'assignments' => array('ann' => 1, 'ben' => 1),
				'leadership' => $this->leadership(array(1 => array('overseerParticipantId' => 'ann'))),
				'retiredGroupIds' => array(2),
			)
		);
		$this->revokeManageAccess();

		try {
			Group_Builder::discard(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected a membership-only manager to be unable to clear access-managed draft changes.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertCount(1, $this->db->plans);

		$this->grantManageAccess();
		self::assertFalse(Group_Builder::discard(array('expectedVersion' => 1, 'confirm' => true))['hasDraft']);
	}

	public function test_an_unreadable_encrypted_draft_requires_an_access_manager_for_safe_discard(): void {
		$this->savePlan(array('expectedVersion' => 0, 'assignments' => array('ann' => 2, 'ben' => 1)));
		$this->db->plans[0]['payload_encrypted'] = 'not-a-valid-envelope';

		$plan = Group_Builder::get();
		self::assertTrue($plan['hasDraft']);
		self::assertSame(1, $plan['version']);
		self::assertTrue($plan['hasConflicts']);
		self::assertSame('draft_unreadable', $plan['conflicts'][0]['type']);
		try {
			Group_Builder::discard(array('expectedVersion' => 1, 'confirm' => true));
			self::fail('Expected an unreadable draft to require access management.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
		}
		self::assertCount(1, $this->db->plans);

		$this->grantManageAccess();
		self::assertFalse(Group_Builder::discard(array('expectedVersion' => 1, 'confirm' => true))['hasDraft']);
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	private function savePlan(array $input): array {
		if (! array_key_exists('expectedLiveRevision', $input)) {
			$input['expectedLiveRevision'] = Group_Builder::get()['liveRevision'];
		}
		return Group_Builder::save($input);
	}

	/**
	 * @param array<int,array<string,string|null>> $overrides
	 * @return array<int,array{overseerParticipantId:?string,assistantParticipantId:?string}>
	 */
	private function leadership(array $overrides = array()): array {
		$out = array();
		foreach ($this->db->groups as $group) {
			if (1 !== (int) $group['active'] || null !== ($group['deleted_at'] ?? null) || null !== ($group['merged_into_group_id'] ?? null)) {
				continue;
			}
			$groupId = (int) $group['id'];
			$override = $overrides[$groupId] ?? array();
			$out[$groupId] = array(
				'overseerParticipantId' => array_key_exists('overseerParticipantId', $override)
					? $override['overseerParticipantId']
					: ($group['primary_participant_id'] ?: null),
				'assistantParticipantId' => array_key_exists('assistantParticipantId', $override)
					? $override['assistantParticipantId']
					: ($group['assistant_participant_id'] ?: null),
			);
		}
		ksort($out, SORT_NUMERIC);
		return $out;
	}

	/** @return array<string,mixed> */
	private function storedPayload(): array {
		$stored = $this->db->plans[0];
		return Security::decrypt_json((string) $stored['payload_encrypted'], 'group.builder.plan', (string) $stored['public_id'], null);
	}

	/** @param array<string,int|null> $assignments */
	private function storeLegacyV1Draft(array $assignments): void {
		$publicId = 'legacy-plan';
		$base = array('ann' => 1, 'ben' => 1);
		ksort($assignments, SORT_STRING);
		$this->db->plans = array(
			array(
				'id' => 1,
				'public_id' => $publicId,
				'status' => 'draft',
				'payload_encrypted' => Security::encrypt_json(
					array(
						'formatVersion' => 1,
						'baseGroupIds' => array(1, 2),
						'baseAssignments' => $base,
						'assignments' => $assignments,
					),
					'group.builder.plan',
					$publicId,
					null
				),
				'key_id' => 'test-key',
				'version' => 1,
				'updated_by' => (int) $GLOBALS['clm_test_current_user_id'],
				'created_at' => '2026-08-01 00:00:00',
				'updated_at' => '2026-08-01 00:00:00',
			),
		);
	}

	/** @param array<string,int|null> $assignments */
	private function storeLegacyV2Draft(array $assignments): void {
		$publicId = 'legacy-v2-plan';
		$base = array('ann' => 1, 'ben' => 1);
		ksort($assignments, SORT_STRING);
		$leadership = array(
			array(
				'groupId' => 1,
				'overseerParticipantId' => $this->db->groups[0]['primary_participant_id'] ?: null,
				'assistantParticipantId' => $this->db->groups[0]['assistant_participant_id'] ?: null,
			),
			array(
				'groupId' => 2,
				'overseerParticipantId' => $this->db->groups[1]['primary_participant_id'] ?: null,
				'assistantParticipantId' => $this->db->groups[1]['assistant_participant_id'] ?: null,
			),
		);
		$this->db->plans = array(
			array(
				'id' => 1,
				'public_id' => $publicId,
				'status' => 'draft',
				'payload_encrypted' => Security::encrypt_json(
					array(
						'formatVersion' => 2,
						'baseGroupIds' => array(1, 2),
						'baseAssignments' => $base,
						'assignments' => $assignments,
						'baseLeadership' => $leadership,
						'leadership' => $leadership,
					),
					'group.builder.plan',
					$publicId,
					null
				),
				'key_id' => 'test-key',
				'version' => 1,
				'updated_by' => (int) $GLOBALS['clm_test_current_user_id'],
				'created_at' => '2026-08-01 00:00:00',
				'updated_at' => '2026-08-01 00:00:00',
			),
		);
	}

	private function grantManageAccess(): void {
		$GLOBALS['clm_test_users'][(int) $GLOBALS['clm_test_current_user_id']]->add_cap(Capabilities::MANAGE_ACCESS);
	}

	private function revokeManageAccess(): void {
		$GLOBALS['clm_test_users'][(int) $GLOBALS['clm_test_current_user_id']]->remove_cap(Capabilities::MANAGE_ACCESS);
	}

	private function seedCongregation(int $userId): void {
		$this->db->groups = array(
			$this->group(1, 'north', 'North'),
			$this->group(2, 'south', 'South'),
		);
		$this->db->scopeRows = array(
			array('user_id' => $userId, 'group_id' => 1, 'revoked_at' => null),
			array('user_id' => $userId, 'group_id' => 2, 'revoked_at' => null),
		);
		$this->db->participants = array(
			'ann' => $this->person('ann', 'Ann', 'North', 1, true),
			'ben' => $this->person('ben', 'Ben', 'South', 1, false),
		);
	}

	/** @return array<string,mixed> */
	private function group(int $id, string $publicId, string $label): array {
		return array(
			'id' => $id,
			'public_id' => $publicId,
			'label' => $label,
			'primary_participant_id' => null,
			'assistant_participant_id' => null,
			'display_order' => $id,
			'active' => 1,
			'updated_at' => '2026-08-01 00:00:00',
			'deleted_at' => null,
			'merged_into_group_id' => null,
		);
	}

	/** @return array<string,mixed> */
	private function person(string $id, string $first, string $last, int $groupId, bool $elder = false): array {
		return array(
			'id' => $id,
			'group_id' => $groupId,
			'first_name' => $first,
			'last_name' => $last,
			'gender' => 'F',
			'active' => 1,
			'is_baptized' => 1,
			'is_elder' => $elder ? 1 : 0,
			'is_ministerial_servant' => 0,
			'join_date' => null,
			'leave_date' => null,
			'private_payload_encrypted' => null,
			'private_payload_key_id' => null,
		);
	}

	/** @param array<string,mixed> $plan */
	private function proposed(string $id, array $plan): mixed {
		foreach ($plan['participants'] as $row) {
			if ($id === $row['id']) {
				return $row['proposedGroupId'];
			}
		}
		return null;
	}

	private function lastAudit(): string {
		$row = $this->db->auditRows[array_key_last($this->db->auditRows)] ?? array();
		return (string) ($row['action_name'] ?? '');
	}

	private function firstLockQueryIndex(string $table): int {
		foreach ($this->db->queries as $index => $query) {
			if (str_contains($query, $table) && str_contains($query, 'FOR UPDATE')) {
				return $index;
			}
		}
		self::fail('Expected a locking query for ' . $table . '.');
	}

	private function resetLocks(): void {
		(new ReflectionProperty(Access::class, 'group_cache'))->setValue(null, array());
		(new ReflectionProperty(Access::class, 'provisioning_lock_held'))->setValue(null, false);
		(new ReflectionProperty(Support_Digest_Lock::class, 'held'))->setValue(null, false);
		(new ReflectionProperty(Db::class, 'transaction_depth'))->setValue(null, 0);
		(new ReflectionProperty(Db::class, 'transaction_poison'))->setValue(null, null);
	}
}
