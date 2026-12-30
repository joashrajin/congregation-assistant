<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Installer;
use PHPUnit\Framework\TestCase;

final class GroupManagementWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var list<array<string,mixed>> */
	public array $groups = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<string,bool> */
	public array $references = array();
	/** @var array<string,list<int>> */
	public array $referencesByGroup = array();
	/** @var list<array{user_id:int,group_id:int,revoked_at:?string}> */
	public array $scopeRows = array();
	public bool $scopeHistory = false;
	public bool $activeScope = false;
	public bool $failAudit = false;
	public bool $failOrderVerification = false;
	public bool $failInviteLock = false;
	public bool $failScopeLock = false;
	public bool $failScopeContinuityRead = false;
	public bool $failAllocationReferenceRead = false;
	public ?string $failReferenceTable = null;
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	/** @var array{groups:list<array<string,mixed>>,scopes:list<array{user_id:int,group_id:int,revoked_at:?string}>}|null */
	private ?array $snapshot = null;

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
					default => "'" . addslashes((string) $value) . "'",
				};
			},
			$query
		);
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if ('START TRANSACTION' === $query) {
			$this->snapshot = array('groups' => $this->groups, 'scopes' => $this->scopeRows);
			return 1;
		}
		if ('ROLLBACK' === $query) {
			if (is_array($this->snapshot)) {
				$this->groups = $this->snapshot['groups'];
				$this->scopeRows = $this->snapshot['scopes'];
			}
			$this->snapshot = null;
			return 1;
		}
		if ('COMMIT' === $query) {
			$this->snapshot = null;
			return 1;
		}
		if (str_contains($query, 'INSERT INTO `wp_clm_overseer_groups`')) {
			if (! preg_match("/VALUES \\((\\d+),(\\d+),'[^']*',NULL,(\\d+),'[^']*'\\)/", $query, $match)) {
				return false;
			}
			$userId = (int) $match[1];
			$groupId = (int) $match[2];
			foreach ($this->scopeRows as $index => $row) {
				if ($row['user_id'] === $userId && $row['group_id'] === $groupId) {
					$this->scopeRows[$index]['revoked_at'] = null;
					return 1;
				}
			}
			$this->scopeRows[] = array('user_id' => $userId, 'group_id' => $groupId, 'revoked_at' => null);
			return 1;
		}
		return 0;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ('SELECT DATABASE()' === $query) {
			return 'groups_test';
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return '1';
		}
		if (str_contains($query, 'SELECT display_order FROM') && str_contains($query, 'wp_clm_groups')) {
			$orders = array_column(
				array_filter($this->groups, static fn (array $row): bool => null === $row['deleted_at']),
				'display_order'
			);
			return $orders === array() ? null : (string) max($orders);
		}
		if (str_contains($query, 'wp_clm_overseer_groups')) {
			return str_contains($query, 'revoked_at IS NULL')
				? ($this->activeScope ? '91' : null)
				: ($this->scopeHistory ? '91' : null);
		}
		if (str_contains($query, 'wp_clm_territories') && str_contains($query, 'allocation_group_id =')) {
			if ($this->failAllocationReferenceRead) {
				$this->last_error = 'forced territory allocation reference failure';
				return null;
			}
			return true === ($this->references['wp_clm_territories.allocation_group_id'] ?? false) ? '1' : null;
		}
		if (preg_match('/FROM `?(wp_clm_[a-z_]+)`? WHERE group_id = /', $query, $match)) {
			return true === ($this->references[$match[1]] ?? false) ? '1' : null;
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output = ARRAY_A): ?array {
		unset($output);
		$this->queries[] = $query;
		if (str_contains($query, 'FROM `wp_clm_participants`') && preg_match("/WHERE id = '([^']+)'/", $query, $match)) {
			return $this->participants[stripslashes($match[1])] ?? null;
		}
		if (! preg_match("/public_id = '([^']+)'/", $query, $match)) {
			return null;
		}
		foreach ($this->groups as $row) {
			if ($row['public_id'] === stripslashes($match[1]) && null === $row['deleted_at']) {
				return $row;
			}
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($output);
		$this->queries[] = $query;
		$rows = array_values(array_filter($this->groups, static fn (array $row): bool => null === $row['deleted_at']));
		if (str_contains($query, 'ORDER BY id FOR UPDATE')) {
			usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
		} else {
			usort($rows, static fn (array $a, array $b): int => array($a['display_order'], $a['id']) <=> array($b['display_order'], $b['id']));
		}
		return $rows;
	}

	/** @return list<string> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		if (preg_match('/SELECT DISTINCT (allocation_group_id|group_id) FROM `?(wp_clm_[a-z_]+)`? WHERE \1 IN \(([^)]+)\)/', $query, $match)) {
			$column = $match[1];
			$table = $match[2];
			$requestedIds = array_values(array_filter(array_map('intval', explode(',', $match[3])), static fn (int $id): bool => $id > 0));
			if ('allocation_group_id' === $column && 'wp_clm_territories' === $table) {
				if ($this->failAllocationReferenceRead || 'wp_clm_territories.allocation_group_id' === $this->failReferenceTable) {
					$this->last_error = 'forced territory allocation reference failure';
					return array();
				}
				if (isset($this->referencesByGroup['wp_clm_territories.allocation_group_id'])) {
					return array_map('strval', array_values(array_intersect($requestedIds, $this->referencesByGroup['wp_clm_territories.allocation_group_id'])));
				}
				return true === ($this->references['wp_clm_territories.allocation_group_id'] ?? false)
					? array_map('strval', $requestedIds)
					: array();
			}
			if ($table === $this->failReferenceTable) {
				$this->last_error = 'forced reference read failure on ' . $table;
				return array();
			}
			if ('wp_clm_overseer_groups' === $table && str_contains($query, 'revoked_at IS NULL')) {
				if (isset($this->referencesByGroup['wp_clm_overseer_groups'])) {
					return array_map('strval', array_values(array_intersect($requestedIds, $this->referencesByGroup['wp_clm_overseer_groups'])));
				}
				$fromScopes = array();
				foreach ($this->scopeRows as $row) {
					if (null === $row['revoked_at'] && in_array($row['group_id'], $requestedIds, true)) {
						$fromScopes[$row['group_id']] = true;
					}
				}
				if ($this->activeScope) {
					return array_map('strval', $requestedIds);
				}
				return array_map('strval', array_keys($fromScopes));
			}
			if (isset($this->referencesByGroup[$table])) {
				return array_map('strval', array_values(array_intersect($requestedIds, $this->referencesByGroup[$table])));
			}
			return true === ($this->references[$table] ?? false)
				? array_map('strval', $requestedIds)
				: array();
		}
		if (str_contains($query, 'SELECT id FROM `wp_clm_groups`') && str_contains($query, 'active = 1')) {
			if ($this->failScopeContinuityRead) {
				$this->last_error = 'forced scope continuity group failure';
				return array();
			}
			$rows = array_values(array_filter($this->groups, static fn (array $row): bool => 1 === (int) $row['active'] && null === $row['deleted_at']));
			usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
			return array_map(static fn (array $row): string => (string) $row['id'], $rows);
		}
		if (str_contains($query, 'SELECT user_id FROM `wp_clm_overseer_groups`') && str_contains($query, 'GROUP BY user_id')) {
			if ($this->failScopeContinuityRead) {
				$this->last_error = 'forced scope continuity user failure';
				return array();
			}
			$activeIds = array_map(
				static fn (array $row): int => (int) $row['id'],
				array_values(array_filter($this->groups, static fn (array $row): bool => 1 === (int) $row['active'] && null === $row['deleted_at']))
			);
			$coverage = array();
			foreach ($this->scopeRows as $row) {
				if (null === $row['revoked_at'] && in_array($row['group_id'], $activeIds, true)) {
					$coverage[$row['user_id']][$row['group_id']] = true;
				}
			}
			$users = array_keys(array_filter($coverage, static fn (array $groups): bool => array() === array_diff($activeIds, array_map('intval', array_keys($groups)))));
			sort($users, SORT_NUMERIC);
			return array_map('strval', $users);
		}
		if (str_contains($query, 'FROM `wp_clm_overseer_groups` og') && preg_match('/WHERE og.user_id = (\d+)/', $query, $match)) {
			$userId = (int) $match[1];
			$activeIds = array_fill_keys(
				array_map(
					static fn (array $row): int => (int) $row['id'],
					array_values(array_filter($this->groups, static fn (array $row): bool => 1 === (int) $row['active'] && null === $row['deleted_at']))
				),
				true
			);
			$groups = array();
			foreach ($this->scopeRows as $row) {
				if ($row['user_id'] === $userId && null === $row['revoked_at'] && isset($activeIds[$row['group_id']])) {
					$groups[] = (string) $row['group_id'];
				}
			}
			sort($groups, SORT_NUMERIC);
			return $groups;
		}
		if (str_contains($query, 'wp_clm_emergency_invites')) {
			if ($this->failInviteLock) {
				$this->last_error = 'forced invitation lock failure';
			}
			return array();
		}
		if (str_contains($query, 'wp_clm_overseer_groups')) {
			if ($this->failScopeLock) {
				$this->last_error = 'forced scope lock failure';
				return array();
			}
			return $this->activeScope ? array('91') : array();
		}
		if ($this->failOrderVerification && str_contains($query, 'SELECT public_id FROM')) {
			$this->last_error = 'forced order verification read failure';
			return array();
		}
		$rows = array_values(array_filter($this->groups, static fn (array $row): bool => null === $row['deleted_at']));
		usort($rows, static fn (array $a, array $b): int => array($a['display_order'], $a['id']) <=> array($b['display_order'], $b['id']));
		return array_map(static fn (array $row): string => (string) $row['public_id'], $rows);
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($formats, $whereFormats);
		$this->updates[] = array('table' => $table, 'data' => $data, 'where' => $where);
		foreach ($this->groups as $index => $row) {
			if ((int) $row['id'] !== (int) ($where['id'] ?? 0)) {
				continue;
			}
			if (array_key_exists('deleted_at', $where) && null !== $row['deleted_at']) {
				return 0;
			}
			$this->groups[$index] = array_merge($row, $data);
			return 1;
		}
		return 0;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		$this->inserts[] = array('table' => $table, 'data' => $data);
		if ('wp_clm_groups' === $table) {
			$ids = array_column($this->groups, 'id');
			$this->insert_id = $ids === array() ? 1 : max($ids) + 1;
			$this->groups[] = array_merge(
				array(
					'id' => $this->insert_id,
					'primary_participant_id' => null,
					'setup_placeholder' => 0,
					'deleted_at' => null,
				),
				$data
			);
			return 1;
		}
		if ('wp_clm_audit_log' === $table && $this->failAudit) {
			$this->last_error = 'forced audit failure';
			return false;
		}
		$this->insert_id = count($this->inserts);
		return 1;
	}
}

final class GroupsTest extends TestCase {
	private mixed $originalWpdb;
	private array $originalUsers;
	private array $originalUserMeta;
	private array $originalUserMetaUpdates;
	private array $originalGetUsersCalls;
	private array $originalCleanUserCacheCalls;
	private mixed $originalCleanUserCacheHook;
	private bool $originalUserMetaWriteFailure;
	private int $originalUserId;
	private string $originalSession;
	private bool $originalSsl;
	private GroupManagementWpdb $db;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalUsers = (array) $GLOBALS['clm_test_users'];
		$this->originalUserMeta = (array) $GLOBALS['clm_test_user_meta'];
		$this->originalUserMetaUpdates = (array) $GLOBALS['clm_test_user_meta_updates'];
		$this->originalGetUsersCalls = (array) $GLOBALS['clm_test_get_users_calls'];
		$this->originalCleanUserCacheCalls = (array) $GLOBALS['clm_test_clean_user_cache_calls'];
		$this->originalCleanUserCacheHook = $GLOBALS['clm_test_clean_user_cache_hook'];
		$this->originalUserMetaWriteFailure = (bool) $GLOBALS['clm_test_user_meta_write_failure'];
		$this->originalUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalSession = (string) $GLOBALS['clm_test_session_token'];
		$this->originalSsl = (bool) $GLOBALS['clm_test_ssl'];
		$this->db = new GroupManagementWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['clm_test_current_user_id'] = 71;
		$GLOBALS['clm_test_session_token'] = 'group-management-session';
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_get_users_calls'] = array();
		$GLOBALS['clm_test_clean_user_cache_calls'] = array();
		$GLOBALS['clm_test_clean_user_cache_hook'] = null;
		$GLOBALS['clm_test_user_meta_write_failure'] = false;
		$GLOBALS['clm_test_users'][71] = new WP_User(
			71,
			array('administrator'),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_ACCESS => true,
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_user_meta'] = $this->originalUserMeta;
		$GLOBALS['clm_test_user_meta_updates'] = $this->originalUserMetaUpdates;
		$GLOBALS['clm_test_get_users_calls'] = $this->originalGetUsersCalls;
		$GLOBALS['clm_test_clean_user_cache_calls'] = $this->originalCleanUserCacheCalls;
		$GLOBALS['clm_test_clean_user_cache_hook'] = $this->originalCleanUserCacheHook;
		$GLOBALS['clm_test_user_meta_write_failure'] = $this->originalUserMetaWriteFailure;
		$GLOBALS['clm_test_current_user_id'] = $this->originalUserId;
		$GLOBALS['clm_test_session_token'] = $this->originalSession;
		$GLOBALS['clm_test_ssl'] = $this->originalSsl;
		parent::tearDown();
	}

	public function test_update_assigns_and_clears_eligible_leadership_with_exact_preconditions(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));
		$this->db->participants = array(
			'elder-one' => $this->participant('elder-one', 1, true, true, false),
			'servant-one' => $this->participant('servant-one', 1, true, false, true),
		);

		$assigned = Groups::update(
			'one',
			array(
				'overseerParticipantId' => 'servant-one',
				'assistantParticipantId' => 'elder-one',
				'expectedUpdatedAt' => '2029-12-01 10:00:00',
				'expectedOverseerParticipantId' => null,
				'expectedAssistantParticipantId' => null,
				'expectedActive' => true,
			)
		);

		self::assertSame('servant-one', $assigned['overseerParticipantId']);
		self::assertSame('elder-one', $assigned['assistantParticipantId']);
		self::assertSame('servant-one', $this->db->groups[0]['primary_participant_id']);
		self::assertSame('elder-one', $this->db->groups[0]['assistant_participant_id']);
		self::assertSame(
			array('added_count' => 0, 'updated_fields' => array('group_overseer', 'group_assistant')),
			json_decode((string) $this->lastAudit('group.update')['metadata'], true)
		);
		// Naming a leader gives his publisher connection the group's reports, so who gained the role is audited.
		self::assertSame(
			array(
				array('servant-one', 1, array('assigned' => true, 'leaderRole' => 'overseer')),
				array('elder-one', 1, array('assigned' => true, 'leaderRole' => 'assistant')),
			),
			$this->leaderAudits()
		);
		$groupLock = $this->firstQueryIndex("public_id = 'one' AND deleted_at IS NULL AND merged_into_group_id IS NULL FOR UPDATE");
		$overseerLock = $this->firstQueryIndex("FROM `wp_clm_participants` WHERE id = 'servant-one' LIMIT 1 FOR UPDATE");
		self::assertLessThan($overseerLock, $groupLock);

		$cleared = Groups::update(
			'one',
			array(
				'overseerParticipantId' => null,
				'assistantParticipantId' => null,
				'expectedUpdatedAt' => $assigned['updatedAt'],
				'expectedOverseerParticipantId' => 'servant-one',
				'expectedAssistantParticipantId' => 'elder-one',
				'expectedActive' => true,
			)
		);

		self::assertNull($cleared['overseerParticipantId']);
		self::assertNull($cleared['assistantParticipantId']);
		self::assertNull($this->db->groups[0]['primary_participant_id']);
		self::assertNull($this->db->groups[0]['assistant_participant_id']);
		// And who lost it.
		self::assertSame(
			array(
				array('servant-one', 1, array('assigned' => false, 'leaderRole' => 'overseer')),
				array('elder-one', 1, array('assigned' => false, 'leaderRole' => 'assistant')),
			),
			array_slice($this->leaderAudits(), 2)
		);

		// Swapping the two roles audits both publishers for both roles.
		$swapped = Groups::update(
			'one',
			array(
				'overseerParticipantId' => 'servant-one',
				'assistantParticipantId' => 'elder-one',
				'expectedUpdatedAt' => $cleared['updatedAt'],
				'expectedOverseerParticipantId' => null,
				'expectedAssistantParticipantId' => null,
				'expectedActive' => true,
			)
		);
		$before = count($this->leaderAudits());
		Groups::update(
			'one',
			array(
				'overseerParticipantId' => 'elder-one',
				'assistantParticipantId' => 'servant-one',
				'expectedUpdatedAt' => $swapped['updatedAt'],
				'expectedOverseerParticipantId' => 'servant-one',
				'expectedAssistantParticipantId' => 'elder-one',
				'expectedActive' => true,
			)
		);
		self::assertSame(
			array(
				array('servant-one', 1, array('assigned' => false, 'leaderRole' => 'overseer')),
				array('elder-one', 1, array('assigned' => true, 'leaderRole' => 'overseer')),
				array('elder-one', 1, array('assigned' => false, 'leaderRole' => 'assistant')),
				array('servant-one', 1, array('assigned' => true, 'leaderRole' => 'assistant')),
			),
			array_slice($this->leaderAudits(), $before)
		);
	}

	public function test_update_audit_reports_only_values_that_differ_from_the_locked_row(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));
		$this->db->groups[0]['primary_participant_id'] = 'elder-one';
		$this->db->groups[0]['assistant_participant_id'] = 'servant-one';
		$this->db->participants = array(
			'elder-one' => $this->participant('elder-one', 1, true, true, false),
			'servant-one' => $this->participant('servant-one', 1, true, false, true),
		);
		$common = array(
			'active' => true,
			'overseerParticipantId' => 'elder-one',
			'assistantParticipantId' => 'servant-one',
			'expectedOverseerParticipantId' => 'elder-one',
			'expectedAssistantParticipantId' => 'servant-one',
			'expectedActive' => true,
		);

		$renamed = Groups::update(
			'one',
			array_merge($common, array('label' => 'Renamed', 'expectedUpdatedAt' => '2029-12-01 10:00:00'))
		);

		self::assertSame(
			array('added_count' => 0, 'updated_fields' => array('label')),
			json_decode((string) $this->lastAudit()['metadata'], true)
		);

		Groups::update(
			'one',
			array_merge($common, array('label' => 'Renamed', 'expectedUpdatedAt' => $renamed['updatedAt']))
		);

		self::assertSame(
			array('added_count' => 0, 'updated_fields' => array()),
			json_decode((string) $this->lastAudit()['metadata'], true)
		);
		self::assertSame(array(), $this->leaderAudits(), 'Leaders sent again unchanged are not audited as changed.');
	}

	public function test_update_rejects_ineligible_and_duplicate_leadership_before_writing(): void {
		$cases = array(
			array('overseerParticipantId' => 'publisher-one'),
			array('assistantParticipantId' => 'publisher-one'),
			array('overseerParticipantId' => 'inactive-elder'),
			array('overseerParticipantId' => 'elder-two'),
			array('assistantParticipantId' => 'departing-servant'),
			array('overseerParticipantId' => 'elder-one', 'assistantParticipantId' => 'elder-one'),
		);

		foreach ($cases as $index => $mutation) {
			$this->db = new GroupManagementWpdb();
			$GLOBALS['wpdb'] = $this->db;
			$this->db->groups = array($this->group(1, 'one', 'One', 1, true));
			$this->db->participants = array(
				'elder-one' => $this->participant('elder-one', 1, true, true, false),
				'servant-one' => $this->participant('servant-one', 1, true, false, true),
				'publisher-one' => $this->participant('publisher-one', 1, true, false, false),
				'inactive-elder' => $this->participant('inactive-elder', 1, false, true, false),
				'elder-two' => $this->participant('elder-two', 2, true, true, false),
				'departing-servant' => array_merge(
					$this->participant('departing-servant', 1, true, false, true),
					array('leave_date' => '2030-05-01')
				),
			);
			$input = array_merge(
				$mutation,
				array(
					'expectedUpdatedAt' => '2029-12-01 10:00:00',
					'expectedOverseerParticipantId' => null,
					'expectedAssistantParticipantId' => null,
					'expectedActive' => true,
				)
			);

			try {
				Groups::update('one', $input);
				self::fail('Expected invalid group leadership to be rejected for case ' . $index . '.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame(5 === $index ? 'duplicate_group_leadership' : 'invalid_group_leadership', $error->error_code());
			}

			self::assertNull($this->db->groups[0]['primary_participant_id']);
			self::assertNull($this->db->groups[0]['assistant_participant_id']);
			self::assertSame(array(), $this->db->updates);
			self::assertSame(array(), $this->db->inserts);
			self::assertContains('ROLLBACK', $this->db->queries);
		}
	}

	public function test_update_rejects_every_stale_group_precondition_before_writing(): void {
		$cases = array(
			array(
				'row' => array(),
				'input' => array('expectedUpdatedAt' => '2029-12-01 09:59:59'),
			),
			array(
				'row' => array('primary_participant_id' => 'current-overseer'),
				'input' => array('expectedOverseerParticipantId' => null),
			),
			array(
				'row' => array('assistant_participant_id' => 'current-assistant'),
				'input' => array('expectedAssistantParticipantId' => null),
			),
			array(
				'row' => array(),
				'input' => array('expectedActive' => false),
			),
		);

		foreach ($cases as $index => $case) {
			$this->db = new GroupManagementWpdb();
			$GLOBALS['wpdb'] = $this->db;
			$this->db->groups = array(array_merge($this->group(1, 'one', 'One', 1, true), $case['row']));

			try {
				Groups::update('one', array_merge(array('label' => 'Changed'), $case['input']));
				self::fail('Expected a stale group update to be rejected for case ' . $index . '.');
			} catch (Domain_Error $error) {
				self::assertSame(409, $error->status());
				self::assertSame('group_update_conflict', $error->error_code());
			}

			self::assertSame('One', $this->db->groups[0]['label']);
			self::assertSame(array(), $this->db->updates);
			self::assertSame(array(), $this->db->inserts);
			self::assertContains('ROLLBACK', $this->db->queries);
		}
	}

	public function test_update_rejects_a_malformed_timestamp_before_starting_a_transaction(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));

		try {
			Groups::update('one', array('label' => 'Changed', 'expectedUpdatedAt' => '2029-02-31 10:00:00'));
			self::fail('Expected a malformed update timestamp to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(400, $error->status());
			self::assertSame('invalid_request', $error->error_code());
		}

		self::assertSame(array(), $this->db->queries);
		self::assertSame('One', $this->db->groups[0]['label']);
	}

	public function test_stale_deactivation_precondition_is_checked_before_transactional_writes(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));

		try {
			Groups::update('one', array('active' => false, 'expectedActive' => false));
			self::fail('Expected stale deactivation to be rejected before writes.');
		} catch (Domain_Error $error) {
			self::assertSame('group_update_conflict', $error->error_code());
		}

		self::assertTrue($this->hasQuery('SELECT id FROM `wp_clm_emergency_invites`'));
		self::assertFalse($this->hasQuery('UPDATE `wp_clm_emergency_invites`'));
		self::assertFalse($this->hasQuery('DELETE FROM `wp_clm_public_sessions`'));
		self::assertSame(array(), $this->db->updates);
		self::assertSame(1, $this->db->groups[0]['active']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_update_rolls_back_leadership_when_the_mandatory_audit_fails(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));
		$this->db->participants = array(
			'elder-one' => $this->participant('elder-one', 1, true, true, false),
		);
		$this->db->failAudit = true;

		try {
			Groups::update(
				'one',
				array(
					'overseerParticipantId' => 'elder-one',
					'expectedOverseerParticipantId' => null,
					'expectedAssistantParticipantId' => null,
					'expectedActive' => true,
				)
			);
			self::fail('Expected an unaudited leadership change to roll back.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit', strtolower($error->getMessage()));
		}

		self::assertNull($this->db->groups[0]['primary_participant_id']);
		self::assertSame('2029-12-01 10:00:00', $this->db->groups[0]['updated_at']);
		self::assertContains('ROLLBACK', $this->db->queries);
		$groupLock = $this->firstQueryIndex("public_id = 'one' AND deleted_at IS NULL AND merged_into_group_id IS NULL FOR UPDATE");
		$participantLock = $this->firstQueryIndex("FROM `wp_clm_participants` WHERE id = 'elder-one' LIMIT 1 FOR UPDATE");
		self::assertLessThan($participantLock, $groupLock);
		self::assertSame(
			array('added_count' => 0, 'updated_fields' => array('group_overseer')),
			json_decode((string) $this->lastAudit()['metadata'], true)
		);
	}

	public function test_reorder_persists_an_exact_permutation_including_inactive_groups(): void {
		$this->db->groups = array(
			$this->group(4, 'north', 'North', 1, true),
			$this->group(9, 'south', 'South', 2, false),
			$this->group(17, 'west', 'West', 3, true),
		);

		Groups::reorder(array('publicIds' => array('west', 'north', 'south')));

		self::assertSame(array(2, 3, 1), array_column($this->db->groups, 'display_order'));
		self::assertTrue($this->hasQuery('SELECT id,public_id,display_order'));
		self::assertTrue($this->hasQuery('ORDER BY display_order,id FOR UPDATE'));
		self::assertSame('group.reorder', $this->lastAudit()['action_name']);
		self::assertSame('COMMIT', $this->db->queries[array_search('COMMIT', $this->db->queries, true)]);
	}

	public function test_create_appends_after_live_groups_without_reusing_a_tombstone_position(): void {
		$this->db->groups = array(
			$this->group(4, 'north', 'North', 7, true),
			$this->group(9, 'deleted', 'Deleted group', 500, false, '2030-01-01 11:00:00'),
		);

		$created = Groups::create(array('label' => 'South', 'active' => true));

		self::assertSame('South', $created['label']);
		self::assertSame(8, $created['displayOrder']);
		self::assertTrue($this->hasQuery('WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order DESC'));
		self::assertSame('group.create', $this->lastAudit()['action_name']);
	}

	public function test_active_group_creation_extends_only_healthy_complete_congregation_wide_accounts(): void {
		$this->db->groups = array(
			$this->group(1, 'one', 'One', 1, true),
			$this->group(2, 'two', 'Two', 2, true),
		);
		$this->db->scopeRows = array(
			array('user_id' => 101, 'group_id' => 1, 'revoked_at' => null),
			array('user_id' => 101, 'group_id' => 2, 'revoked_at' => null),
			array('user_id' => 102, 'group_id' => 1, 'revoked_at' => null),
			array('user_id' => 103, 'group_id' => 1, 'revoked_at' => null),
			array('user_id' => 103, 'group_id' => 2, 'revoked_at' => null),
			array('user_id' => 104, 'group_id' => 1, 'revoked_at' => null),
			array('user_id' => 104, 'group_id' => 2, 'revoked_at' => null),
		);
		$GLOBALS['clm_test_users'][101] = $this->exactRoleUser(101, Capabilities::ROLE_COORDINATOR);
		$GLOBALS['clm_test_users'][102] = $this->exactRoleUser(102, Capabilities::ROLE_SERVICE_OVERSEER);
		$GLOBALS['clm_test_users'][103] = $this->exactRoleUser(103, Capabilities::ROLE_GROUP_OVERSEER);
		$GLOBALS['clm_test_users'][104] = $this->exactRoleUser(104, Capabilities::ROLE_SECRETARY, true);

		$created = Groups::create(array('label' => 'Three', 'active' => true));
		$newGroupId = (int) $created['id'];

		self::assertContains(array('user_id' => 101, 'group_id' => $newGroupId, 'revoked_at' => null), $this->db->scopeRows);
		self::assertNotContains(array('user_id' => 102, 'group_id' => $newGroupId, 'revoked_at' => null), $this->db->scopeRows);
		self::assertNotContains(array('user_id' => 103, 'group_id' => $newGroupId, 'revoked_at' => null), $this->db->scopeRows);
		self::assertNotContains(array('user_id' => 104, 'group_id' => $newGroupId, 'revoked_at' => null), $this->db->scopeRows);
		self::assertSame(array(1, 2, $newGroupId), get_user_meta(101, 'clm_overseer_group_scopes', true));
		self::assertSame(array('added_count' => 1), json_decode((string) $this->lastAudit()['metadata'], true));
		self::assertTrue($this->hasQuery('GROUP BY user_id HAVING COUNT(DISTINCT group_id) = 2'));
		self::assertContains(101, $GLOBALS['clm_test_clean_user_cache_calls']);
	}

	public function test_first_active_group_extends_healthy_congregation_wide_accounts(): void {
		$GLOBALS['clm_test_users'][106] = $this->exactRoleUser(106, Capabilities::ROLE_SECRETARY);
		for ($userId = 200; $userId <= 700; ++$userId) {
			$GLOBALS['clm_test_users'][$userId] = new WP_User($userId, array('subscriber'), array('read' => true));
		}

		$created = Groups::create(array('label' => 'First', 'active' => true));
		$newGroupId = (int) $created['id'];

		self::assertContains(array('user_id' => 106, 'group_id' => $newGroupId, 'revoked_at' => null), $this->db->scopeRows);
		self::assertSame(array($newGroupId), get_user_meta(106, 'clm_overseer_group_scopes', true));
		self::assertSame(array('added_count' => 1), json_decode((string) $this->lastAudit()['metadata'], true));
		self::assertNotEmpty(array_filter($GLOBALS['clm_test_get_users_calls'], static fn (array $call): bool => 501 === ($call['number'] ?? null)
			&& array(
				Capabilities::ROLE_COORDINATOR,
				Capabilities::ROLE_SERVICE_OVERSEER,
				Capabilities::ROLE_SECRETARY,
			) === ($call['role__in'] ?? null)));
	}

	public function test_first_active_group_fails_closed_when_eligible_accounts_exceed_the_bound(): void {
		for ($userId = 2000; $userId <= 2500; ++$userId) {
			$GLOBALS['clm_test_users'][$userId] = $this->exactRoleUser($userId, Capabilities::ROLE_COORDINATOR);
		}

		try {
			Groups::create(array('label' => 'First', 'active' => true));
			self::fail('Expected the bounded congregation-wide account snapshot to fail closed.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('coverage', $error->getMessage());
		}

		self::assertSame(array(), $this->db->groups);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_scope_continuity_reloads_each_candidate_after_acquiring_the_lock(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));
		$this->db->scopeRows = array(array('user_id' => 107, 'group_id' => 1, 'revoked_at' => null));
		$GLOBALS['clm_test_users'][107] = $this->exactRoleUser(107, Capabilities::ROLE_COORDINATOR);
		$GLOBALS['clm_test_clean_user_cache_hook'] = function (int $userId): void {
			if (107 === $userId) {
				$GLOBALS['clm_test_users'][107] = $this->exactRoleUser(107, Capabilities::ROLE_GROUP_OVERSEER);
			}
		};

		$created = Groups::create(array('label' => 'Two', 'active' => true));

		self::assertContains(107, $GLOBALS['clm_test_clean_user_cache_calls']);
		self::assertNotContains(array('user_id' => 107, 'group_id' => (int) $created['id'], 'revoked_at' => null), $this->db->scopeRows);
		self::assertSame(array('added_count' => 0), json_decode((string) $this->lastAudit()['metadata'], true));
	}

	public function test_committed_scope_extension_survives_a_compatibility_mirror_failure(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));
		$this->db->scopeRows = array(array('user_id' => 108, 'group_id' => 1, 'revoked_at' => null));
		$GLOBALS['clm_test_users'][108] = $this->exactRoleUser(108, Capabilities::ROLE_SERVICE_OVERSEER);
		$GLOBALS['clm_test_user_meta_write_failure'] = true;

		$created = Groups::create(array('label' => 'Two', 'active' => true));
		$newGroupId = (int) $created['id'];

		self::assertCount(2, $this->db->groups);
		self::assertContains(array('user_id' => 108, 'group_id' => $newGroupId, 'revoked_at' => null), $this->db->scopeRows);
		self::assertSame(array(1, $newGroupId), \CLM\OverseerSuite\Access::user_groups(108));
		self::assertSame('', get_user_meta(108, 'clm_overseer_group_scopes', true));
	}

	public function test_inactive_creation_defers_scope_continuity_until_reactivation(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));
		$this->db->scopeRows = array(array('user_id' => 105, 'group_id' => 1, 'revoked_at' => null));
		$GLOBALS['clm_test_users'][105] = $this->exactRoleUser(105, Capabilities::ROLE_SERVICE_OVERSEER);

		$created = Groups::create(array('label' => 'Two', 'active' => false));
		$newGroupId = (int) $created['id'];
		self::assertNotContains(array('user_id' => 105, 'group_id' => $newGroupId, 'revoked_at' => null), $this->db->scopeRows);

		Groups::update((string) $created['publicId'], array('active' => true));

		self::assertContains(array('user_id' => 105, 'group_id' => $newGroupId, 'revoked_at' => null), $this->db->scopeRows);
		self::assertSame(array(1, $newGroupId), get_user_meta(105, 'clm_overseer_group_scopes', true));
		self::assertSame(array('added_count' => 1, 'updated_fields' => array('active')), json_decode((string) $this->lastAudit()['metadata'], true));
	}

	public function test_active_group_creation_fails_closed_when_scope_continuity_cannot_be_read(): void {
		$this->db->groups = array($this->group(1, 'one', 'One', 1, true));
		$this->db->failScopeContinuityRead = true;

		try {
			Groups::create(array('label' => 'Two', 'active' => true));
			self::fail('Expected unverifiable congregation-wide scope continuity to abort creation.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('coverage', $error->getMessage());
		}

		self::assertCount(1, $this->db->groups);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_reorder_rejects_duplicates_and_stale_or_deleted_collection_ids(): void {
		$this->db->groups = array(
			$this->group(1, 'one', 'One', 1, true),
			$this->group(2, 'two', 'Two', 2, false),
			$this->group(3, 'deleted', 'Deleted group', 0, false, '2030-01-01 11:00:00'),
		);

		foreach (
			array(
				array('one', 'one'),
				array('one'),
				array('one', 'two', 'deleted'),
			) as $publicIds
		) {
			try {
				Groups::reorder(array('publicIds' => $publicIds));
				self::fail('Expected an invalid or stale group order to be rejected.');
			} catch (Domain_Error $error) {
				self::assertContains($error->status(), array(400, 409));
			}
		}
		self::assertSame(array(1, 2, 0), array_column($this->db->groups, 'display_order'));
	}

	public function test_reorder_rolls_back_every_position_when_the_mandatory_audit_fails(): void {
		$this->db->groups = array(
			$this->group(1, 'one', 'One', 1, true),
			$this->group(2, 'two', 'Two', 2, false),
			$this->group(3, 'three', 'Three', 3, true),
		);
		$this->db->failAudit = true;

		try {
			Groups::reorder(array('publicIds' => array('three', 'one', 'two')));
			self::fail('Expected an unaudited order change to roll back.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit', strtolower($error->getMessage()));
		}

		self::assertSame(array(1, 2, 3), array_column($this->db->groups, 'display_order'));
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_reorder_rolls_back_when_database_verification_fails_even_if_the_read_looks_empty(): void {
		$this->db->groups = array(
			$this->group(1, 'one', 'One', 1, true),
			$this->group(2, 'two', 'Two', 2, true),
		);
		$this->db->failOrderVerification = true;

		try {
			Groups::reorder(array('publicIds' => array('two', 'one')));
			self::fail('Expected an unverifiable order change to roll back.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('verified', strtolower($error->getMessage()));
		}

		self::assertSame(array(1, 2), array_column($this->db->groups, 'display_order'));
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_delete_unused_requires_an_inactive_unreferenced_group(): void {
		$this->db->groups = array($this->group(7, 'group-seven', 'Group Seven', 1, true));
		try {
			Groups::delete_unused('group-seven');
			self::fail('Expected an active group to be retained.');
		} catch (Domain_Error $error) {
			self::assertSame('group_active', $error->error_code());
		}

		$this->db->groups[0]['active'] = 0;
		$this->db->references['wp_clm_participants'] = true;
		try {
			Groups::delete_unused('group-seven');
			self::fail('Expected a referenced group to be retained.');
		} catch (Domain_Error $error) {
			self::assertSame('group_not_empty', $error->error_code());
		}
		self::assertNull($this->db->groups[0]['deleted_at']);
		self::assertSame('Group Seven', $this->db->groups[0]['label']);
	}

	public function test_group_list_says_why_delete_would_be_refused_without_locking(): void {
		$this->db->groups = array(
			$this->group(2, 'in-use', 'Group 1', 1, true),
			$this->group(6, 'old', 'Group 5', 2, false),
		);
		$this->db->references['wp_clm_assignments'] = true;
		$this->db->scopeRows = array(array('user_id' => 71, 'group_id' => 2, 'revoked_at' => null));

		self::assertArrayNotHasKey('deleteBlockedReason', Groups::all()[1], 'Only the Groups page asks for the checks.');
		$this->db->queries = array();
		$list = Groups::all(true);
		self::assertNull($list[0]['deleteBlockedReason']);
		self::assertSame('This group has congregation records and cannot be deleted. Keep it inactive instead.', $list[1]['deleteBlockedReason']);
		foreach ($this->db->queries as $query) {
			self::assertStringNotContainsString('FOR UPDATE', $query, 'Listing groups never locks: ' . $query);
		}

		try {
			Groups::delete_unused('old');
			self::fail('Expected the referenced group to be retained.');
		} catch (Domain_Error $error) {
			self::assertSame($list[1]['deleteBlockedReason'], $error->getMessage());
			self::assertSame('group_not_empty', $error->error_code());
		}

		$this->db->references = array('wp_clm_territory_allocation_cycles' => true);
		self::assertSame('This group has territory progress history and cannot be deleted. Keep it inactive instead.', Groups::all(true)[1]['deleteBlockedReason']);

		$this->db->references = array();
		$this->db->activeScope = true;
		self::assertSame('This group still has active overseer access. Deactivate it and try again.', Groups::all(true)[1]['deleteBlockedReason']);

		$this->db->activeScope = false;
		$this->db->references = array('wp_clm_assignments' => true);
		$this->db->failAllocationReferenceRead = true;
		self::assertNull(Groups::all(true)[1]['deleteBlockedReason'], 'A check that cannot be read never fails the list.');
		$this->db->failAllocationReferenceRead = false;

		$this->db->references = array();
		self::assertNull(Groups::all(true)[1]['deleteBlockedReason']);
		Groups::delete_unused('old');
		self::assertNotNull($this->db->groups[1]['deleted_at']);
	}

	public function test_delete_blocked_reasons_respects_precedence_handles_errors_and_stops_early(): void {
		$this->db->queries = array();
		self::assertSame(array(), Groups::delete_blocked_reasons(array()));
		self::assertSame(array(), $this->db->queries, 'Empty input should execute no SQL queries.');

		$groupActive = $this->group(1, 'g-active', 'Active Group', 1, true);
		$groupLeader = $this->group(2, 'g-leader', 'Leader Group', 2, false);
		$groupLeader['primary_participant_id'] = 'participant-1';
		$groupAlloc = $this->group(3, 'g-alloc', 'Alloc Group', 3, false);
		$groupCycle = $this->group(4, 'g-cycle', 'Cycle Group', 4, false);
		$groupScope = $this->group(5, 'g-scope', 'Scope Group', 5, false);
		$groupOwned = $this->group(6, 'g-owned', 'Owned Group', 6, false);
		$groupClean = $this->group(7, 'g-clean', 'Clean Group', 7, false);

		$this->db->groups = array(
			$groupActive,
			$groupLeader,
			$groupAlloc,
			$groupCycle,
			$groupScope,
			$groupOwned,
			$groupClean,
		);
		// Give lower-precedence references to higher-precedence groups to verify exact precedence.
		$this->db->referencesByGroup = array(
			'wp_clm_territories.allocation_group_id' => array(2, 3),
			'wp_clm_territory_allocation_cycles' => array(3, 4),
			'wp_clm_overseer_groups' => array(3, 4, 5),
			'wp_clm_public_witnessing_shifts' => array(3, 4, 5, 6),
		);

		$this->db->queries = array();
		$list = Groups::all(true);
		$reasonsById = array();
		foreach ($list as $item) {
			$reasonsById[$item['id']] = $item['deleteBlockedReason'];
		}

		self::assertNull($reasonsById[1]);
		self::assertSame('This group has congregation records and cannot be deleted. Keep it inactive instead.', $reasonsById[2]);
		self::assertSame('Reassign this group\'s territories before deactivating or deleting it.', $reasonsById[3]);
		self::assertSame('This group has territory progress history and cannot be deleted. Keep it inactive instead.', $reasonsById[4]);
		self::assertSame('This group still has active overseer access. Deactivate it and try again.', $reasonsById[5]);
		self::assertSame('This group has congregation records and cannot be deleted. Keep it inactive instead.', $reasonsById[6]);
		self::assertNull($reasonsById[7]);

		// Verify leader-assigned group 2 was never queried in SQL.
		foreach ($this->db->queries as $query) {
			if (str_contains($query, 'SELECT DISTINCT')) {
				self::assertDoesNotMatchRegularExpression('/IN \([^)]*\b2\b[^)]*\)/', $query);
			}
		}

		// Verify early stop: when all inactive groups resolve on the first check, only 1 SELECT DISTINCT runs.
		$this->db->queries = array();
		$earlyReasons = Groups::delete_blocked_reasons(array(3, 3));
		self::assertSame(
			array(3 => 'Reassign this group\'s territories before deactivating or deleting it.'),
			$earlyReasons
		);
		self::assertCount(1, $this->db->queries);

		// Verify database error mid-batch preserves higher-precedence reasons and fails open to null for unresolved IDs.
		$this->db->failReferenceTable = 'wp_clm_territory_allocation_cycles';
		$errorReasons = Groups::delete_blocked_reasons(array(3, 4, 6));
		$this->db->failReferenceTable = null;
		self::assertSame(
			array(
				3 => 'Reassign this group\'s territories before deactivating or deleting it.',
				4 => null,
				6 => null,
			),
			$errorReasons
		);

		// Verify large IN (...) lists are chunked safely across prepared statements.
		$largeIds = range(100, 304); // 205 IDs -> 2 chunks of 200 and 5.
		$this->db->referencesByGroup = array(
			'wp_clm_territories.allocation_group_id' => $largeIds,
		);
		$this->db->queries = array();
		$chunkedReasons = Groups::delete_blocked_reasons($largeIds);
		self::assertCount(205, $chunkedReasons);
		self::assertSame(
			'Reassign this group\'s territories before deactivating or deleting it.',
			$chunkedReasons[304]
		);
		self::assertCount(2, $this->db->queries, '205 IDs should be split into 2 chunks of at most 200.');
	}

	public function test_the_group_list_gives_the_same_reason_as_the_refused_delete_for_every_reference(): void {
		$tables = array_merge(
			array('territories.allocation_group_id', 'territory_allocation_cycles'),
			Installer::group_owned_tables()
		);
		foreach ($tables as $table) {
			$this->db->groups = array($this->group(6, 'old', 'Group 5', 1, false));
			$this->db->references = array('wp_clm_' . $table => true);
			$listed = Groups::all(true)[0]['deleteBlockedReason'];
			self::assertIsString($listed, $table);
			try {
				Groups::delete_unused('old');
				self::fail($table . ': the delete was not refused.');
			} catch (Domain_Error $error) {
				self::assertSame($listed, $error->getMessage(), $table);
			}
		}
	}

	public function test_group_list_delete_checks_use_constant_query_count_for_5_and_10_inactive_groups(): void {
		$counts = array();
		foreach (array(5, 10) as $inactiveCount) {
			$groups = array($this->group(1, 'active-1', 'Active 1', 1, true));
			for ($i = 1; $i <= $inactiveCount; $i++) {
				$id = $i + 10;
				$groups[] = $this->group($id, 'inactive-' . $i, 'Inactive ' . $i, $i + 1, false);
			}
			$this->db->groups = $groups;
			$this->db->references = array();
			$this->db->referencesByGroup = array();
			$this->db->activeScope = false;
			$this->db->scopeRows = array();
			$this->db->queries = array();

			$list = Groups::all(true);
			self::assertCount($inactiveCount + 1, $list);
			foreach ($list as $item) {
				self::assertNull($item['deleteBlockedReason']);
			}

			$selectCount = count(array_filter(
				$this->db->queries,
				static fn (string $q): bool => str_starts_with(ltrim($q), 'SELECT')
			));
			$counts[$inactiveCount] = $selectCount;
		}

		self::assertLessThanOrEqual(30, $counts[5]);
		self::assertSame($counts[5], $counts[10], 'SELECT query count must stay constant regardless of inactive group count.');
	}

	public function test_delete_unused_rejects_a_primary_participant_reference(): void {
		$this->db->groups = array($this->group(6, 'group-six', 'Group Six', 1, false));
		$this->db->groups[0]['primary_participant_id'] = 'participant-six';

		try {
			Groups::delete_unused('group-six');
			self::fail('Expected a group primary to prevent deletion.');
		} catch (Domain_Error $error) {
			self::assertSame('group_not_empty', $error->error_code());
		}

		self::assertNull($this->db->groups[0]['deleted_at']);
	}

	public function test_delete_unused_rejects_active_overseer_access(): void {
		$this->db->groups = array($this->group(8, 'group-eight', 'Group Eight', 1, false));
		$this->db->activeScope = true;

		try {
			Groups::delete_unused('group-eight');
			self::fail('Expected active group access to prevent deletion.');
		} catch (Domain_Error $error) {
			self::assertSame('group_has_access', $error->error_code());
		}

		self::assertNull($this->db->groups[0]['deleted_at']);
		self::assertTrue($this->hasQuery('FROM `wp_clm_overseer_groups` WHERE group_id = 8'));
		self::assertTrue($this->hasQuery('revoked_at IS NULL'));
	}

	public function test_delete_unused_retains_revoked_scope_history_without_blocking_an_empty_group(): void {
		$this->db->groups = array($this->group(10, 'group-ten', 'Group Ten', 1, false));
		$this->db->scopeHistory = true;

		Groups::delete_unused('group-ten');

		self::assertNotNull($this->db->groups[0]['deleted_at']);
		self::assertTrue($this->db->scopeHistory);
	}

	public function test_delete_unused_retains_a_minimal_hidden_audit_tombstone(): void {
		$this->db->groups = array($this->group(12, 'mistake', 'Accidental Group', 8, false));

		Groups::delete_unused('mistake');

		$row = $this->db->groups[0];
		self::assertSame(12, $row['id']);
		self::assertSame('mistake', $row['public_id']);
		self::assertSame('Deleted group', $row['label']);
		self::assertSame(0, $row['display_order']);
		self::assertSame(0, $row['active']);
		self::assertSame($row['updated_at'], $row['deleted_at']);
		self::assertSame('group.delete', $this->lastAudit()['action_name']);
		self::assertTrue($this->hasQuery('FOR UPDATE'));

		try {
			Groups::by_public_id('mistake', true);
			self::fail('Expected a tombstoned group to be hidden.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
		}
	}

	public function test_delete_unused_rolls_back_when_the_mandatory_audit_fails(): void {
		$this->db->groups = array($this->group(5, 'five', 'Five', 1, false));
		$this->db->failAudit = true;

		try {
			Groups::delete_unused('five');
			self::fail('Expected the failed mandatory audit to roll back deletion.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit', strtolower($error->getMessage()));
		}
		self::assertSame('Five', $this->db->groups[0]['label']);
		self::assertNull($this->db->groups[0]['deleted_at']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_territory_allocation_responsibility_blocks_every_group_unavailability_path(): void {
		foreach (array('update', 'delete', 'delete_unused') as $operation) {
			$this->db = new GroupManagementWpdb();
			$this->db->groups = array(
				$this->group(16, 'responsibility', 'Responsibility Group', 1, 'delete_unused' !== $operation),
			);
			$this->db->references['wp_clm_territories.allocation_group_id'] = true;
			$GLOBALS['wpdb'] = $this->db;

			try {
				match ($operation) {
					'update' => Groups::update('responsibility', array('active' => false)),
					'delete' => Groups::delete('responsibility'),
					default => Groups::delete_unused('responsibility'),
				};
				self::fail('Expected territory allocation responsibility to retain the group.');
			} catch (Domain_Error $error) {
				self::assertSame('group_not_empty', $error->error_code());
				self::assertStringContainsString('Reassign', $error->getMessage());
			}

			self::assertSame('delete_unused' === $operation ? 0 : 1, $this->db->groups[0]['active']);
			self::assertNull($this->db->groups[0]['deleted_at']);
			self::assertSame(array(), $this->db->updates);
			self::assertContains('ROLLBACK', $this->db->queries);
			$groupLock = $this->firstQueryIndex("public_id = 'responsibility' AND deleted_at IS NULL AND merged_into_group_id IS NULL FOR UPDATE");
			$allocationCheck = $this->firstQueryIndex('allocation_group_id = 16 LIMIT 1 FOR UPDATE');
			self::assertLessThan($allocationCheck, $groupLock);
			self::assertFalse($this->db->references['wp_clm_territories'] ?? false);
		}
	}

	public function test_territory_allocation_reference_errors_fail_closed_for_every_group_unavailability_path(): void {
		foreach (array('update', 'delete', 'delete_unused') as $operation) {
			$this->db = new GroupManagementWpdb();
			$this->db->groups = array(
				$this->group(17, 'unverifiable', 'Unverifiable Group', 1, 'delete_unused' !== $operation),
			);
			$this->db->failAllocationReferenceRead = true;
			$GLOBALS['wpdb'] = $this->db;

			try {
				match ($operation) {
					'update' => Groups::update('unverifiable', array('active' => false)),
					'delete' => Groups::delete('unverifiable'),
					default => Groups::delete_unused('unverifiable'),
				};
				self::fail('Expected an allocation responsibility read failure to retain the group.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('responsibility could not be verified', $error->getMessage());
			}

			self::assertSame('delete_unused' === $operation ? 0 : 1, $this->db->groups[0]['active']);
			self::assertNull($this->db->groups[0]['deleted_at']);
			self::assertSame(array(), $this->db->updates);
			self::assertContains('ROLLBACK', $this->db->queries);
			$groupLock = $this->firstQueryIndex("public_id = 'unverifiable' AND deleted_at IS NULL AND merged_into_group_id IS NULL FOR UPDATE");
			$allocationCheck = $this->firstQueryIndex('allocation_group_id = 17 LIMIT 1 FOR UPDATE');
			self::assertLessThan($allocationCheck, $groupLock);
		}
	}

	public function test_deactivation_fails_closed_when_invitation_locks_cannot_be_acquired(): void {
		$this->db->groups = array($this->group(14, 'fourteen', 'Fourteen', 1, true));
		$this->db->failInviteLock = true;

		try {
			Groups::delete('fourteen');
			self::fail('Expected an invitation lock failure to abort deactivation.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('invitations', strtolower($error->getMessage()));
		}

		self::assertSame(1, $this->db->groups[0]['active']);
		self::assertSame(array(), $this->db->updates);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_deactivation_fails_closed_on_scope_lock_error_and_uses_invite_first_order(): void {
		$this->db->groups = array($this->group(15, 'fifteen', 'Fifteen', 1, true));
		$this->db->failScopeLock = true;

		try {
			Groups::delete('fifteen');
			self::fail('Expected a scope lock failure to abort deactivation.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('scopes', strtolower($error->getMessage()));
		}

		$inviteLock = $this->firstQueryIndex('wp_clm_emergency_invites');
		$groupLock = $this->firstQueryIndex("public_id = 'fifteen' AND deleted_at IS NULL AND merged_into_group_id IS NULL FOR UPDATE");
		$sessionLock = $this->firstQueryIndex('wp_clm_public_sessions');
		self::assertLessThan($groupLock, $inviteLock);
		self::assertLessThan($sessionLock, $groupLock);
		self::assertSame(1, $this->db->groups[0]['active']);
		self::assertSame(array(), $this->db->updates);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	/** @return array<string,mixed> */
	private function group(int $id, string $publicId, string $label, int $displayOrder, bool $active, ?string $deletedAt = null): array {
		return array(
			'id' => $id,
			'public_id' => $publicId,
			'label' => $label,
			'primary_participant_id' => null,
			'assistant_participant_id' => null,
			'setup_placeholder' => 0,
			'display_order' => $displayOrder,
			'active' => $active ? 1 : 0,
			'created_at' => '2029-12-01 10:00:00',
			'updated_at' => '2029-12-01 10:00:00',
			'deleted_at' => $deletedAt,
			'merged_into_group_id' => null,
		);
	}

	/** @return array<string,mixed> */
	private function participant(string $id, int $groupId, bool $active, bool $elder, bool $ministerialServant): array {
		return array(
			'id' => $id,
			'group_id' => $groupId,
			'active' => $active ? 1 : 0,
			'is_elder' => $elder ? 1 : 0,
			'is_ministerial_servant' => $ministerialServant ? 1 : 0,
			'leave_date' => null,
		);
	}

	private function exactRoleUser(int $userId, string $role, bool $drifted = false): WP_User {
		$enabled = array_fill_keys(Capabilities::role_defaults($role), true);
		$caps = array_merge(array_fill_keys(Capabilities::all(), false), $enabled, array($role => true));
		if ($drifted) {
			$caps[Capabilities::VIEW_AUDIT] = ! ($caps[Capabilities::VIEW_AUDIT] ?? false);
		}
		return new WP_User($userId, array($role), $caps);
	}

	private function hasQuery(string $fragment): bool {
		return (bool) array_filter($this->db->queries, static fn (string $query): bool => str_contains($query, $fragment));
	}

	private function firstQueryIndex(string $fragment): int {
		foreach ($this->db->queries as $index => $query) {
			if (str_contains($query, $fragment)) {
				return $index;
			}
		}
		self::fail('Expected query fragment was not recorded: ' . $fragment);
	}

	/** @return array<string,mixed> */
	private function lastAudit(?string $action = null): array {
		$audits = array_values(array_filter($this->db->inserts, static fn (array $insert): bool => 'wp_clm_audit_log' === $insert['table'] && (null === $action || $action === $insert['data']['action_name'])));
		self::assertNotEmpty($audits);
		return $audits[array_key_last($audits)]['data'];
	}

	/** @return list<array{0:string,1:int,2:array<string,mixed>}> participant.group_leader_changed events: participant, group, metadata. */
	private function leaderAudits(): array {
		$out = array();
		foreach ($this->db->inserts as $insert) {
			if ('wp_clm_audit_log' === $insert['table'] && 'participant.group_leader_changed' === $insert['data']['action_name']) {
				self::assertSame('participant', $insert['data']['object_type']);
				$out[] = array((string) $insert['data']['object_id'], (int) $insert['data']['actor_group_id'], json_decode((string) $insert['data']['metadata'], true));
			}
		}
		return $out;
	}
}
