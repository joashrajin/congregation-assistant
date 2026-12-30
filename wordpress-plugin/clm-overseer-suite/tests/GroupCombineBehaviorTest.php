<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Security;
use PHPUnit\Framework\TestCase;

/**
 * Purpose-built in-memory database double for the group-combine transaction.
 *
 * It models only the rows that this behavior test owns. Returning empty,
 * verified collections for every other supported group-owned table keeps the
 * test focused on the public combine contract rather than SQL-string snapshots.
 */
final class GroupCombineBehaviorWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $users = 'wp_users';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var list<array<string,mixed>> */
	public array $groups = array();
	/** @var list<array<string,mixed>> */
	public array $participants = array();
	/** @var list<array{user_id:int,group_id:int,revoked_at:?string}> */
	public array $scopes = array();
	/** @var list<array<string,mixed>> */
	public array $pairingGrants = array();
	/** @var list<array<string,mixed>> */
	public array $devices = array();
	/** @var list<array{wp_user_id:int,participant_id:string}> */
	public array $userLinks = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	public ?int $failAuditAt = null;
	public int $auditAttempts = 0;
	public bool $failAdminDeviceRevocation = false;
	public bool $failScopeRefresh = false;
	public bool $failGroupReadAfterCommit = false;
	public int $sourceRevisionAssignmentRows = 0;
	public int $allocationResponsibilityRows = 0;
	public int $mobilePairingLockRows = 0;

	/** @var array<string,mixed>|null */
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

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ('SELECT DATABASE()' === $query) {
			return 'group_combine_behavior';
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return '1';
		}
		// Every unsupported/rekey-required relationship is absent in this fixture.
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output = ARRAY_A): ?array {
		unset($output);
		$this->queries[] = $query;
		if ($this->failGroupReadAfterCommit && in_array('COMMIT', $this->queries, true)) {
			$this->last_error = 'forced post-commit group-read failure';
			return null;
		}
		if (! str_contains($query, 'wp_clm_groups') || ! preg_match("/public_id = '([^']+)'/", $query, $match)) {
			return null;
		}
		$publicId = stripslashes($match[1]);
		foreach ($this->groups as $row) {
			if (
				$row['public_id'] === $publicId
				&& null === $row['deleted_at']
				&& null === $row['merged_into_group_id']
			) {
				return $row;
			}
		}
		return null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($output);
		$this->queries[] = $query;
		$table = $this->tableFromQuery($query);
		if ('wp_clm_groups' === $table) {
			$rows = array_values(array_filter(
				$this->groups,
				static fn (array $row): bool => null === $row['deleted_at'] && null === $row['merged_into_group_id']
			));
			if (preg_match('/id IN \((\d+),(\d+)\)/', $query, $match)) {
				$ids = array((int) $match[1], (int) $match[2]);
				$rows = array_values(array_filter($rows, static fn (array $row): bool => in_array((int) $row['id'], $ids, true)));
				usort($rows, static fn (array $left, array $right): int => (int) $left['id'] <=> (int) $right['id']);
				return $rows;
			}
			usort(
				$rows,
				static fn (array $left, array $right): int => array((int) $left['display_order'], (int) $left['id']) <=> array((int) $right['display_order'], (int) $right['id'])
			);
			return $rows;
		}
		if ('wp_clm_participants' === $table && preg_match('/group_id = (\d+)/', $query, $match)) {
			$groupId = (int) $match[1];
			return array_values(array_filter(
				$this->participants,
				static fn (array $row): bool => $groupId === (int) $row['group_id']
			));
		}
		return array();
	}

	/** @return list<string|int> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		if (str_contains($query, 'SELECT id FROM `wp_clm_mobile_pairing_grants`')) {
			if ($this->mobilePairingLockRows > 0) {
				return $this->syntheticIds('mobile-pairing-', $this->mobilePairingLockRows);
			}
			$participantIds = $this->quotedInValues($query, 'participant_id');
			$userIds = array_values(array_unique(array_merge(
				$this->integerInValues($query, 'wp_user_id'),
				$this->integerInValues($query, 'created_by')
			)));
			$ids = array();
			foreach ($this->pairingGrants as $row) {
				if (
					(
						in_array((string) ($row['participant_id'] ?? ''), $participantIds, true)
						|| in_array((int) ($row['wp_user_id'] ?? 0), $userIds, true)
						|| in_array((int) ($row['created_by'] ?? 0), $userIds, true)
					)
					&& null === ($row['consumed_at'] ?? null)
					&& null === $row['revoked_at']
				) {
					$ids[] = (string) $row['id'];
				}
			}
			sort($ids, SORT_STRING);
			return $ids;
		}
		if (str_contains($query, 'SELECT id FROM `wp_clm_mobile_devices`')) {
			$participantIds = $this->quotedInValues($query, 'participant_id');
			$userIds = $this->integerInValues($query, 'wp_user_id');
			$ids = array();
			foreach ($this->devices as $row) {
				if (
					(
						in_array((string) ($row['participant_id'] ?? ''), $participantIds, true)
						|| in_array((int) ($row['wp_user_id'] ?? 0), $userIds, true)
					)
					&& null === $row['revoked_at']
				) {
					$ids[] = (string) $row['id'];
				}
			}
			sort($ids, SORT_STRING);
			return $ids;
		}
		if (str_contains($query, 'SELECT id FROM `wp_clm_service_schedule_revision_assignments`') && str_contains($query, 'WHERE group_id = 20')) {
			return $this->syntheticIds('revision-detail-', $this->sourceRevisionAssignmentRows);
		}
		if (str_contains($query, 'SELECT id FROM `wp_clm_territories`') && str_contains($query, 'WHERE allocation_group_id = 20')) {
			return $this->syntheticIds('responsibility-', $this->allocationResponsibilityRows);
		}
		if (
			str_contains($query, 'SELECT user_id FROM `wp_clm_overseer_groups`')
			&& preg_match('/group_id = (\d+)/', $query, $match)
		) {
			$groupId = (int) $match[1];
			return array_values(array_map(
				static fn (array $row): string => (string) $row['user_id'],
				array_filter(
					$this->scopes,
					static fn (array $row): bool => $groupId === $row['group_id'] && null === $row['revoked_at']
				)
			));
		}
		if (str_contains($query, 'SELECT og.group_id') && preg_match('/og.user_id = (\d+)/', $query, $match)) {
			if ($this->failScopeRefresh) {
				$this->last_error = 'forced post-commit scope-refresh failure';
				return array();
			}
			$userId = (int) $match[1];
			$liveGroups = array_fill_keys(
				array_map(
					static fn (array $row): int => (int) $row['id'],
					array_filter(
						$this->groups,
						static fn (array $row): bool => 1 === (int) $row['active'] && null === $row['deleted_at'] && null === $row['merged_into_group_id']
					)
				),
				true
			);
			$groups = array();
			foreach ($this->scopes as $row) {
				if ($userId === $row['user_id'] && null === $row['revoked_at'] && isset($liveGroups[$row['group_id']])) {
					$groups[] = (string) $row['group_id'];
				}
			}
			sort($groups, SORT_NUMERIC);
			return $groups;
		}
		if (str_contains($query, 'SELECT wp_user_id FROM `wp_clm_user_links`')) {
			$ids = $this->quotedInValues($query, 'participant_id');
			$users = array();
			foreach ($this->userLinks as $row) {
				if (in_array($row['participant_id'], $ids, true)) {
					$users[] = (string) $row['wp_user_id'];
				}
			}
			return array_values(array_unique($users));
		}
		if (str_contains($query, 'SELECT id FROM `wp_clm_groups`') && str_contains($query, 'active = 1')) {
			return array_map(
				static fn (array $row): string => (string) $row['id'],
				array_values(array_filter(
					$this->groups,
					static fn (array $row): bool => 1 === (int) $row['active'] && null === $row['deleted_at'] && null === $row['merged_into_group_id']
				))
			);
		}
		// Lock and bounded-count reads for every other supported collection are empty.
		return array();
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if ('START TRANSACTION' === $query) {
			$this->snapshot = array(
				'groups'       => $this->groups,
				'participants' => $this->participants,
				'scopes'       => $this->scopes,
				'pairing'      => $this->pairingGrants,
				'devices'      => $this->devices,
				'inserts'      => $this->inserts,
				'insert_id'    => $this->insert_id,
			);
			return 1;
		}
		if ('ROLLBACK' === $query) {
			if (is_array($this->snapshot)) {
				$this->groups       = $this->snapshot['groups'];
				$this->participants = $this->snapshot['participants'];
				$this->scopes       = $this->snapshot['scopes'];
				$this->pairingGrants = $this->snapshot['pairing'];
				$this->devices      = $this->snapshot['devices'];
				$this->inserts      = $this->snapshot['inserts'];
				$this->insert_id    = $this->snapshot['insert_id'];
			}
			$this->snapshot = null;
			return 1;
		}
		if ('COMMIT' === $query) {
			$this->snapshot = null;
			return 1;
		}

		if (str_starts_with($query, 'UPDATE `wp_clm_overseer_groups` SET revoked_at')) {
			$now = $this->assignedString($query, 'revoked_at');
			$groupId = $this->whereInt($query, 'group_id');
			$count = 0;
			foreach ($this->scopes as $index => $row) {
				if ($groupId === $row['group_id'] && null === $row['revoked_at']) {
					$this->scopes[$index]['revoked_at'] = $now;
					++$count;
				}
			}
			return $count;
		}
		if (str_starts_with($query, 'UPDATE `wp_clm_mobile_pairing_grants` SET revoked_at')) {
			$now = $this->assignedString($query, 'revoked_at');
			$participants = $this->quotedInValues($query, 'participant_id');
			$userIds = array_values(array_unique(array_merge(
				$this->integerInValues($query, 'wp_user_id'),
				$this->integerInValues($query, 'created_by')
			)));
			$count = 0;
			foreach ($this->pairingGrants as $index => $row) {
				$participantMatch = $participants !== array() && in_array((string) ($row['participant_id'] ?? ''), $participants, true);
				$userMatch = in_array((int) ($row['wp_user_id'] ?? 0), $userIds, true) || in_array((int) ($row['created_by'] ?? 0), $userIds, true);
				if (($participantMatch || $userMatch) && null === $row['revoked_at'] && null === ($row['consumed_at'] ?? null)) {
					$this->pairingGrants[$index]['revoked_at'] = $now;
					++$count;
				}
			}
			return $count;
		}
		if (str_starts_with($query, 'UPDATE `wp_clm_mobile_devices` SET revoked_at')) {
			$now = $this->assignedString($query, 'revoked_at');
			$participants = $this->quotedInValues($query, 'participant_id');
			$userIds = $this->integerInValues($query, 'wp_user_id');
			if ($this->failAdminDeviceRevocation && $userIds !== array()) {
				$this->last_error = 'forced administrator-device revocation failure';
				return false;
			}
			$count = 0;
			foreach ($this->devices as $index => $row) {
				$participantMatch = $participants !== array() && in_array((string) ($row['participant_id'] ?? ''), $participants, true);
				$userMatch = in_array((int) ($row['wp_user_id'] ?? 0), $userIds, true);
				if (($participantMatch || $userMatch) && null === $row['revoked_at']) {
					$this->devices[$index]['revoked_at'] = $now;
					$this->devices[$index]['updated_at'] = $this->assignedString($query, 'updated_at');
					++$count;
				}
			}
			return $count;
		}
		return 0;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($formats, $whereFormats);
		$this->updates[] = array('table' => $table, 'data' => $data, 'where' => $where);
		if ('wp_clm_groups' === $table) {
			foreach ($this->groups as $index => $row) {
				if ((int) $row['id'] === (int) ($where['id'] ?? 0)) {
					$this->groups[$index] = array_merge($row, $data);
					return 1;
				}
			}
			return 0;
		}
		if ('wp_clm_participants' === $table) {
			foreach ($this->participants as $index => $row) {
				if ((string) $row['id'] === (string) ($where['id'] ?? '')) {
					$this->participants[$index] = array_merge($row, $data);
					return 1;
				}
			}
			return 0;
		}
		return 0;
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		if ('wp_clm_audit_log' === $table) {
			++$this->auditAttempts;
			if ($this->failAuditAt === $this->auditAttempts) {
				$this->last_error = 'forced mandatory-audit failure';
				return false;
			}
		}
		$this->inserts[] = array('table' => $table, 'data' => $data);
		$this->insert_id = count($this->inserts);
		return 1;
	}

	private function tableFromQuery(string $query): ?string {
		return preg_match('/FROM `?(wp_clm_[a-z_]+)`?/', $query, $match) ? $match[1] : null;
	}

	/** @return list<string> */
	private function quotedInValues(string $query, string $column): array {
		if (! preg_match('/' . preg_quote($column, '/') . ' IN \(([^)]*)\)/', $query, $match)) {
			return array();
		}
		preg_match_all("/'((?:\\\\.|[^'])*)'/", $match[1], $values);
		return array_map('stripslashes', $values[1] ?? array());
	}

	/** @return list<int> */
	private function integerInValues(string $query, string $column): array {
		if (! preg_match('/' . preg_quote($column, '/') . ' IN \(([^)]*)\)/', $query, $match)) {
			return array();
		}
		return array_values(array_filter(
			array_map('intval', preg_split('/\s*,\s*/', trim($match[1])) ?: array()),
			static fn (int $value): bool => $value > 0
		));
	}

	/** @return list<string> */
	private function syntheticIds(string $prefix, int $count): array {
		if ($count <= 0) {
			return array();
		}
		return array_map(static fn (int $index): string => $prefix . $index, range(1, $count));
	}

	private function assignedString(string $query, string $column): string {
		return preg_match('/' . preg_quote($column, '/') . " = '([^']*)'/", $query, $match)
			? stripslashes($match[1])
			: '';
	}

	private function whereInt(string $query, string $column): int {
		return preg_match('/' . preg_quote($column, '/') . ' = (\d+)/', $query, $match) ? (int) $match[1] : 0;
	}

}

final class GroupCombineBehaviorTest extends TestCase {
	private mixed $originalWpdb;
	/** @var array<int,mixed> */
	private array $originalUsers;
	private int $originalUserId;
	private string $originalSession;
	private bool $originalSsl;
	/** @var array<int,mixed> */
	private array $originalUserMeta;
	/** @var list<mixed> */
	private array $originalSessionDestructions;
	/** @var array<int,array<string,array<string,mixed>>> */
	private array $originalSessions;
	/** @var array<int,list<int>> */
	private array $originalGroupCache;
	private GroupCombineBehaviorWpdb $db;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalUsers = (array) $GLOBALS['clm_test_users'];
		$this->originalUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalSession = (string) $GLOBALS['clm_test_session_token'];
		$this->originalSsl = (bool) $GLOBALS['clm_test_ssl'];
		$this->originalUserMeta = (array) $GLOBALS['clm_test_user_meta'];
		$this->originalSessionDestructions = (array) $GLOBALS['clm_test_session_destructions'];
		$this->originalSessions = (array) $GLOBALS['clm_test_sessions'];
		$this->originalGroupCache = (new ReflectionProperty(Access::class, 'group_cache'))->getValue();

		$this->db = new GroupCombineBehaviorWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['clm_test_current_user_id'] = 71;
		$GLOBALS['clm_test_session_token'] = 'group-combine-session';
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_user_meta'] = array();
		$GLOBALS['clm_test_session_destructions'] = array();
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
		$GLOBALS['clm_test_current_user_id'] = $this->originalUserId;
		$GLOBALS['clm_test_session_token'] = $this->originalSession;
		$GLOBALS['clm_test_ssl'] = $this->originalSsl;
		$GLOBALS['clm_test_user_meta'] = $this->originalUserMeta;
		$GLOBALS['clm_test_session_destructions'] = $this->originalSessionDestructions;
		$GLOBALS['clm_test_sessions'] = $this->originalSessions;
		(new ReflectionProperty(Access::class, 'group_cache'))->setValue(null, $this->originalGroupCache);
		parent::tearDown();
	}

	public function test_empty_source_combine_creates_an_audited_tombstone_compacts_defaults_and_revokes_scope(): void {
		$this->seedEstablishedGroupsWithParticipant();
		$this->db->participants = array();
		$this->db->pairingGrants = array();
		$this->db->devices = array();
		$this->db->groups[1]['primary_participant_id'] = null;
		$this->db->groups[1]['assistant_participant_id'] = null;

		$result = Groups::combine('group-two', $this->confirmedInput());

		self::assertSame(0, $result['summary']['participants']);
		self::assertSame(10, $this->groupById(20)['merged_into_group_id']);
		self::assertSame(0, $this->groupById(20)['active']);
		self::assertSame(0, $this->groupById(20)['display_order']);
		self::assertSame('Group 2', $this->groupById(30)['label']);
		self::assertSame(2, $this->groupById(30)['display_order']);
		self::assertNotNull($this->db->scopes[0]['revoked_at']);
		self::assertCount(2, $this->combineAudits());
	}

	public function test_combine_moves_and_rewraps_records_retires_the_source_and_compacts_default_names(): void {
		$this->seedEstablishedGroupsWithParticipant();

		$result = Groups::combine('group-two', $this->confirmedInput());

		self::assertSame('group-one', $result['group']['publicId']);
		self::assertSame(1, $result['summary']['participants']);

		$source = $this->groupById(20);
		self::assertSame(0, $source['active']);
		self::assertSame(0, $source['display_order']);
		self::assertSame(10, $source['merged_into_group_id']);
		self::assertIsString($source['merged_at']);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $source['merged_at']);
		self::assertSame(71, $source['merged_by']);
		self::assertNull($source['primary_participant_id']);
		self::assertNull($source['assistant_participant_id']);

		$renumbered = $this->groupById(30);
		self::assertSame(2, $renumbered['display_order']);
		self::assertSame('Group 2', $renumbered['label']);

		$participant = $this->db->participants[0];
		self::assertSame(10, $participant['group_id']);
		self::assertSame(
			array('phone' => '+27 31 555 0101'),
			Security::decrypt_json((string) $participant['private_payload_encrypted'], 'participant.private', 'participant-one', 10)
		);
		self::assertSame('unit-test-key', $participant['private_payload_key_id']);
		self::assertSame($source['merged_at'], $this->db->pairingGrants[0]['revoked_at']);
		self::assertSame($source['merged_at'], $this->db->devices[0]['revoked_at']);
		self::assertSame($source['merged_at'], $this->db->pairingGrants[1]['revoked_at']);
		self::assertSame($source['merged_at'], $this->db->pairingGrants[2]['revoked_at']);
		self::assertSame($source['merged_at'], $this->db->devices[1]['revoked_at']);
		self::assertSame($source['merged_at'], $this->db->devices[2]['revoked_at']);
		self::assertSame($source['merged_at'], $this->db->scopes[0]['revoked_at']);

		$audits = $this->combineAudits();
		self::assertCount(2, $audits);
		self::assertSame(array(20, 10), array_column($audits, 'actor_group_id'));
		self::assertSame(array('group.combine', 'group.combine'), array_column($audits, 'action_name'));
		self::assertContains(array('user_id' => 88, 'method' => 'destroy_all'), $GLOBALS['clm_test_session_destructions']);
		self::assertContains(array('user_id' => 99, 'method' => 'destroy_all'), $GLOBALS['clm_test_session_destructions']);
		self::assertContains('COMMIT', $this->db->queries);
	}

	public function test_combine_rejects_self_unconfirmed_and_stale_requests_without_partial_mutation(): void {
		$this->seedEstablishedGroupsWithParticipant();
		$originalGroups = $this->db->groups;

		try {
			Groups::combine('group-two', array_merge($this->confirmedInput(), array('targetPublicId' => 'group-two')));
			self::fail('Expected a self-combine request to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_group_combine', $error->error_code());
		}

		try {
			Groups::combine('group-two', array_merge($this->confirmedInput(), array('confirmed' => false)));
			self::fail('Expected an unconfirmed combine request to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame('group_combine_confirmation_required', $error->error_code());
		}

		try {
			Groups::combine('group-two', array_merge($this->confirmedInput(), array('expectedSourceUpdatedAt' => '2029-12-01 09:59:59')));
			self::fail('Expected a stale combine request to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame('group_combine_conflict', $error->error_code());
		}

		self::assertSame($originalGroups, $this->db->groups);
		self::assertSame(20, $this->db->participants[0]['group_id']);
		self::assertNull($this->db->scopes[0]['revoked_at']);
		self::assertSame(array(), $this->combineAudits());
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_second_mandatory_audit_failure_rolls_back_tombstone_rewrap_scope_and_credentials(): void {
		$this->seedEstablishedGroupsWithParticipant();
		$originalGroups = $this->db->groups;
		$originalCiphertext = (string) $this->db->participants[0]['private_payload_encrypted'];
		$this->db->failAuditAt = 2;

		try {
			Groups::combine('group-two', $this->confirmedInput());
			self::fail('Expected the second mandatory combine audit to abort the transaction.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit', strtolower($error->getMessage()));
		}

		self::assertSame(2, $this->db->auditAttempts);
		self::assertSame($originalGroups, $this->db->groups);
		self::assertSame(20, $this->db->participants[0]['group_id']);
		self::assertSame($originalCiphertext, $this->db->participants[0]['private_payload_encrypted']);
		self::assertSame(
			array('phone' => '+27 31 555 0101'),
			Security::decrypt_json($originalCiphertext, 'participant.private', 'participant-one', 20)
		);
		self::assertNull($this->db->pairingGrants[0]['revoked_at']);
		self::assertNull($this->db->devices[0]['revoked_at']);
		self::assertNull($this->db->pairingGrants[1]['revoked_at']);
		self::assertNull($this->db->pairingGrants[2]['revoked_at']);
		self::assertNull($this->db->devices[1]['revoked_at']);
		self::assertNull($this->db->devices[2]['revoked_at']);
		self::assertNull($this->db->scopes[0]['revoked_at']);
		self::assertSame(array(), $this->combineAudits());
		self::assertContains('ROLLBACK', $this->db->queries);
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions']);
	}

	public function test_administrator_mobile_revocation_failure_rolls_back_the_complete_combine(): void {
		$this->seedEstablishedGroupsWithParticipant();
		$originalGroups = $this->db->groups;
		$originalCiphertext = (string) $this->db->participants[0]['private_payload_encrypted'];
		$this->db->failAdminDeviceRevocation = true;

		try {
			Groups::combine('group-two', $this->confirmedInput());
			self::fail('Expected administrator mobile-device revocation to abort the transaction.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('mobile devices', strtolower($error->getMessage()));
		}

		self::assertSame($originalGroups, $this->db->groups);
		self::assertSame(20, $this->db->participants[0]['group_id']);
		self::assertSame($originalCiphertext, $this->db->participants[0]['private_payload_encrypted']);
		self::assertSame(array(null, null, null), array_column($this->db->pairingGrants, 'revoked_at'));
		self::assertSame(array(null, null, null), array_column($this->db->devices, 'revoked_at'));
		self::assertNull($this->db->scopes[0]['revoked_at']);
		self::assertSame(array(), $this->combineAudits());
		self::assertContains('ROLLBACK', $this->db->queries);
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions']);
	}

	public function test_postcommit_cleanup_and_error_reporting_failures_do_not_change_the_success_response(): void {
		$this->seedEstablishedGroupsWithParticipant();
		$this->db->failScopeRefresh = true;
		$this->db->failGroupReadAfterCommit = true;
		$GLOBALS['clm_test_session_destructions'] = new stdClass();
		$reported = array();
		$recorder = static function (string $stage, string $errorClass) use (&$reported): void {
			$reported[] = array($stage, $errorClass);
		};
		$throwingReporter = static function (): void {
			throw new RuntimeException('forced internal-error reporter failure');
		};
		add_action('clm_overseer_internal_error', $recorder, 5, 2);
		add_action('clm_overseer_internal_error', $throwingReporter, 10, 0);

		try {
			$result = Groups::combine('group-two', $this->confirmedInput());
		} finally {
			remove_action('clm_overseer_internal_error', $recorder, 5);
			remove_action('clm_overseer_internal_error', $throwingReporter, 10);
		}

		self::assertSame('group-one', $result['group']['publicId']);
		self::assertSame(1, $result['summary']['participants']);
		self::assertSame(10, $this->groupById(20)['merged_into_group_id']);
		self::assertContains('group_combine_scope_refresh', array_column($reported, 0));
		self::assertContains('group_combine_session_destroy', array_column($reported, 0));
		self::assertContains('COMMIT', $this->db->queries);
	}

	public function test_territory_allocation_responsibility_over_the_global_limit_rolls_back(): void {
		$this->seedEstablishedGroupsWithParticipant();
		$originalGroups = $this->db->groups;
		$this->db->allocationResponsibilityRows = 5001;

		try {
			Groups::combine('group-two', $this->confirmedInput());
			self::fail('Expected oversized territory responsibility to abort the transaction.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('limit', strtolower($error->getMessage()));
		}

		self::assertSame($originalGroups, $this->db->groups);
		self::assertSame(20, $this->db->participants[0]['group_id']);
		self::assertNull($this->db->scopes[0]['revoked_at']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_mobile_bindings_over_the_global_limit_roll_back(): void {
		$this->seedEstablishedGroupsWithParticipant();
		$originalGroups = $this->db->groups;
		$this->db->mobilePairingLockRows = 5001;

		try {
			Groups::combine('group-two', $this->confirmedInput());
			self::fail('Expected oversized mobile bindings to abort the transaction.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('limit', strtolower($error->getMessage()));
		}

		self::assertSame($originalGroups, $this->db->groups);
		self::assertSame(20, $this->db->participants[0]['group_id']);
		self::assertSame(array(null, null, null), array_column($this->db->pairingGrants, 'revoked_at'));
		self::assertSame(array(null, null, null), array_column($this->db->devices, 'revoked_at'));
		self::assertNull($this->db->scopes[0]['revoked_at']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_revision_assignment_total_over_the_global_limit_rolls_back(): void {
		$this->seedEstablishedGroupsWithParticipant();
		$originalGroups = $this->db->groups;
		$this->db->sourceRevisionAssignmentRows = 5001;

		try {
			Groups::combine('group-two', $this->confirmedInput());
			self::fail('Expected oversized service-schedule version details to abort the transaction.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('limit', strtolower($error->getMessage()));
		}

		self::assertSame($originalGroups, $this->db->groups);
		self::assertSame(20, $this->db->participants[0]['group_id']);
		self::assertNull($this->db->scopes[0]['revoked_at']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	private function seedEstablishedGroupsWithParticipant(): void {
		$updated = '2029-12-01 10:00:00';
		$this->db->groups = array(
			$this->group(10, 'group-one', 'Group 1', 1, $updated),
			$this->group(20, 'group-two', 'Group 2', 2, $updated, 'participant-one', 'participant-two'),
			$this->group(30, 'group-three', 'Group 3', 3, $updated),
		);
		$this->db->participants = array(
			array(
				'id' => 'participant-one',
				'group_id' => 20,
				'private_payload_encrypted' => Security::encrypt_json(
					array('phone' => '+27 31 555 0101'),
					'participant.private',
					'participant-one',
					20
				),
				'private_payload_key_id' => 'unit-test-key',
			),
		);
		$this->db->scopes = array(
			array('user_id' => 88, 'group_id' => 20, 'revoked_at' => null),
		);
		$this->db->userLinks = array(
			array('wp_user_id' => 99, 'participant_id' => 'participant-one'),
		);
		$this->db->pairingGrants = array(
			array(
				'id' => 'grant-one',
				'participant_id' => 'participant-one',
				'wp_user_id' => null,
				'created_by' => 71,
				'consumed_at' => null,
				'revoked_at' => null,
			),
			array(
				'id' => 'grant-source-admin',
				'participant_id' => null,
				'wp_user_id' => 88,
				'created_by' => 71,
				'consumed_at' => null,
				'revoked_at' => null,
			),
			array(
				'id' => 'grant-linked-admin',
				'participant_id' => null,
				'wp_user_id' => null,
				'created_by' => 99,
				'consumed_at' => null,
				'revoked_at' => null,
			),
		);
		$this->db->devices = array(
			array(
				'id' => 'device-one',
				'participant_id' => 'participant-one',
				'wp_user_id' => null,
				'revoked_at' => null,
				'updated_at' => '2029-12-01 10:00:00',
			),
			array(
				'id' => 'device-source-admin',
				'participant_id' => null,
				'wp_user_id' => 88,
				'revoked_at' => null,
				'updated_at' => '2029-12-01 10:00:00',
			),
			array(
				'id' => 'device-linked-admin',
				'participant_id' => null,
				'wp_user_id' => 99,
				'revoked_at' => null,
				'updated_at' => '2029-12-01 10:00:00',
			),
		);
	}

	/** @return array<string,mixed> */
	private function group(
		int $id,
		string $publicId,
		string $label,
		int $displayOrder,
		string $updatedAt,
		?string $overseer = null,
		?string $assistant = null
	): array {
		return array(
			'id' => $id,
			'public_id' => $publicId,
			'label' => $label,
			'primary_participant_id' => $overseer,
			'assistant_participant_id' => $assistant,
			'setup_placeholder' => 0,
			'display_order' => $displayOrder,
			'active' => 1,
			'merged_into_group_id' => null,
			'merged_at' => null,
			'merged_by' => null,
			'created_at' => '2029-11-01 10:00:00',
			'updated_at' => $updatedAt,
			'deleted_at' => null,
		);
	}

	/** @return array<string,mixed> */
	private function confirmedInput(): array {
		return array(
			'targetPublicId' => 'group-one',
			'confirmed' => true,
			'expectedSourceUpdatedAt' => '2029-12-01 10:00:00',
			'expectedTargetUpdatedAt' => '2029-12-01 10:00:00',
		);
	}

	/** @return array<string,mixed> */
	private function groupById(int $id): array {
		foreach ($this->db->groups as $row) {
			if ($id === (int) $row['id']) {
				return $row;
			}
		}
		self::fail('Expected group was not retained in the database double.');
	}

	/** @return list<array<string,mixed>> */
	private function combineAudits(): array {
		return array_values(array_map(
			static fn (array $insert): array => $insert['data'],
			array_filter(
				$this->db->inserts,
				static fn (array $insert): bool => 'wp_clm_audit_log' === $insert['table'] && 'group.combine' === $insert['data']['action_name']
			)
		));
	}
}
