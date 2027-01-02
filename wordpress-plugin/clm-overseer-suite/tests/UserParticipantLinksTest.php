<?php
/**
 * Explicit WordPress-user to participant identity link behavior.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\User_Links;
use CLM\OverseerSuite\Rest\Oversight;
use PHPUnit\Framework\TestCase;

/** In-memory wpdb double for account-link transactions and mobile revocation. */
final class UserParticipantLinkWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<int,array<string,mixed>> */
	public array $links = array();
	/** @var array<string,array<string,mixed>> */
	public array $participants = array();
	/** @var array<int,array<string,mixed>> */
	public array $groups = array();
	/** @var array<int,list<int>> */
	public array $userGroups = array();
	/** @var list<array<string,mixed>> */
	public array $pairingGrants = array();
	/** @var list<array<string,mixed>> */
	public array $devices = array();
	/** @var list<array<string,mixed>> */
	public array $auditRows = array();
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<int,mixed>> Prepared arguments matching each logged query. */
	public array $queryArgs = array();
	public bool $failAudit = false;
	public bool $failAdminDeviceRevocation = false;
	public bool $forceDuplicateLinkWrite = false;
	/** @var array<string,array{sql:string,args:array<int,mixed>}> */
	private array $prepared = array();
	/** @var array<string,mixed>|null */
	private ?array $snapshot = null;
	private int $sequence = 0;

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}

	public function prepare(string $query, mixed ...$args): string {
		$key = $query . ' /*user-link-test-' . ++$this->sequence . '*/';
		$this->prepared[$key] = array(
			'sql'  => $query,
			'args' => $args,
		);
		return $key;
	}

	public function get_var(string $query): mixed {
		$sql  = $this->sql($query);
		$args = $this->args($query);
		$this->queries[] = $sql;
		$this->queryArgs[] = $args;
		$this->last_error = '';
		if ('SELECT DATABASE()' === $sql) {
			return 'user_participant_links_test';
		}
		if (str_contains($sql, 'GET_LOCK(') || str_contains($sql, 'RELEASE_LOCK(')) {
			return '1';
		}
		if (str_contains($sql, 'SELECT id FROM %i WHERE wp_user_id')) {
			$userId = (int) ($args[1] ?? 0);
			return isset($this->links[$userId]) ? (string) $this->links[$userId]['id'] : null;
		}
		if (str_contains($sql, 'SELECT wp_user_id FROM %i WHERE participant_id')) {
			$participantId = (string) ($args[1] ?? '');
			$excludedUser = (int) ($args[2] ?? 0);
			foreach ($this->links as $userId => $link) {
				if ($userId !== $excludedUser && $participantId === (string) ($link['participant_id'] ?? '')) {
					return (string) $userId;
				}
			}
			return null;
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $output = ARRAY_A): ?array {
		unset($output);
		$sql  = $this->sql($query);
		$args = $this->args($query);
		$this->queries[] = $sql;
		$this->queryArgs[] = $args;
		$this->last_error = '';
		if (str_contains($sql, 'SELECT id,wp_user_id,participant_id,updated_at')) {
			$userId = (int) ($args[1] ?? 0);
			$link = $this->links[$userId] ?? null;
			return is_array($link)
				? array(
					'id'             => (string) $link['id'],
					'wp_user_id'     => (int) $link['wp_user_id'],
					'participant_id' => $link['participant_id'],
					'updated_at'     => (string) $link['updated_at'],
				)
				: null;
		}
		if (str_contains($sql, 'FROM %i l') && str_contains($sql, 'LEFT JOIN %i p')) {
			$userId = (int) ($args[3] ?? 0);
			$link = $this->links[$userId] ?? null;
			if (! is_array($link) || empty($link['participant_id'])) {
				return null;
			}
			return $this->joinedLink($link);
		}
		if (str_contains($sql, 'SELECT p.group_id,p.first_name,p.last_name')) {
			$participantId = (string) ($args[2] ?? '');
			$participant = $this->participants[$participantId] ?? null;
			if (! is_array($participant)) {
				return null;
			}
			$group = $this->groups[(int) $participant['group_id']] ?? array();
			return array(
				'group_id'           => (int) $participant['group_id'],
				'first_name'         => (string) $participant['first_name'],
				'last_name'          => (string) $participant['last_name'],
				'participant_active' => (int) $participant['active'],
				'group_label'        => $group['label'] ?? null,
				'group_active'       => $group['active'] ?? null,
				'group_deleted_at'   => $group['deleted_at'] ?? null,
			);
		}
		if (str_contains($sql, 'SELECT id,group_id,first_name,last_name,active AS participant_active')) {
			$participantId = (string) ($args[1] ?? '');
			$participant = $this->participants[$participantId] ?? null;
			if (! is_array($participant)) {
				return null;
			}
			$row = array(
				'id'                 => $participantId,
				'group_id'           => (int) $participant['group_id'],
				'first_name'         => (string) $participant['first_name'],
				'last_name'          => (string) $participant['last_name'],
				'participant_active' => (int) $participant['active'],
			);
			// As MySQL: the row carries leave_date only when the locking read selects it.
			if (1 === preg_match('/\bleave_date\b/', (string) strstr($sql, 'FROM', true))) {
				$row['leave_date'] = $participant['leave_date'] ?? null;
			}
			return $row;
		}
		if (str_contains($sql, 'SELECT label AS group_label,active AS group_active')) {
			$group = $this->groups[(int) ($args[1] ?? 0)] ?? null;
			return is_array($group)
				? array(
					'group_label'      => $group['label'] ?? null,
					'group_active'     => $group['active'] ?? null,
					'group_deleted_at' => $group['deleted_at'] ?? null,
				)
				: null;
		}
		return null;
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$args = $this->args($query);
		$this->last_error = '';
		return $this->userGroups[(int) ($args[2] ?? 0)] ?? array();
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $output = ARRAY_A): array {
		unset($output);
		$sql  = $this->sql($query);
		$args = $this->args($query);
		$this->queries[] = $sql;
		$this->queryArgs[] = $args;
		$this->last_error = '';
		if (str_contains($sql, 'SELECT id, public_id, label, display_order FROM %i')) {
			$rows = array();
			foreach ($this->groups as $groupId => $group) {
				if (1 !== (int) ($group['active'] ?? 0) || ! empty($group['deleted_at'])) {
					continue;
				}
				$rows[] = array(
					'id'            => $groupId,
					'public_id'     => $group['public_id'] ?? "group-$groupId",
					'label'         => $group['label'],
					'display_order' => $group['display_order'] ?? $groupId,
				);
			}
			return $rows;
		}
		if (str_contains($sql, 'SELECT og.user_id, og.group_id FROM %i og')) {
			$includedUsers = array_fill_keys(array_map('intval', array_slice($args, 2)), true);
			$rows = array();
			foreach ($this->userGroups as $userId => $groupIds) {
				if (! isset($includedUsers[$userId])) {
					continue;
				}
				foreach ($groupIds as $groupId) {
					$group = $this->groups[$groupId] ?? null;
					if (
						is_array($group)
						&& 1 === (int) ($group['active'] ?? 0)
						&& empty($group['deleted_at'])
					) {
						$rows[] = array(
							'user_id'  => $userId,
							'group_id' => $groupId,
						);
					}
				}
			}
			return $rows;
		}
		if (
			str_contains($sql, 'SELECT l.id,l.wp_user_id,l.participant_id,l.updated_at')
			&& str_contains($sql, 'WHERE l.participant_id IS NOT NULL')
		) {
			$includedUsers = array_fill_keys(array_map('intval', array_slice($args, 3)), true);
			$rows = array();
			foreach ($this->links as $userId => $link) {
				if (isset($includedUsers[$userId]) && ! empty($link['participant_id'])) {
					$rows[] = $this->joinedLink($link);
				}
			}
			usort(
				$rows,
				static fn(array $left, array $right): int =>
					(int) $left['wp_user_id'] <=> (int) $right['wp_user_id']
			);
			return $rows;
		}
		if (str_contains($sql, 'SELECT p.id,p.group_id,p.first_name,p.last_name,g.label AS group_label')) {
			// Read each clause's values from the placeholders inside it, as
			// wpdb::prepare() binds them in order: the site's date follows the
			// group IDs, so it must not be read as one more group.
			$groupList = strpos($sql, 'p.group_id IN (');
			$allowedGroups = false !== $groupList
				? array_fill_keys(
					array_map('intval', $this->boundBetween($sql, $args, $groupList, (int) strpos($sql, ')', $groupList))),
					true
				)
				: array_fill_keys(array_keys($this->groups), true);
			$leaveDateClause = '(p.leave_date IS NULL OR p.leave_date >= %s)';
			$leaveDateAt = strpos($sql, $leaveDateClause);
			if (false === $leaveDateAt && str_contains($sql, 'leave_date')) {
				throw new LogicException('This double does not apply that leave-date predicate.');
			}
			$currentOn = null;
			if (false !== $leaveDateAt) {
				$bound = $this->boundBetween($sql, $args, $leaveDateAt, $leaveDateAt + strlen($leaveDateClause));
				$currentOn = $bound[0] ?? null;
				if (! is_string($currentOn) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $currentOn)) {
					throw new LogicException('The leave-date clause must be bound to a Y-m-d site date, not ' . var_export($currentOn, true) . '.');
				}
			}
			$requiresActiveParticipant = str_contains($sql, 'WHERE p.active = 1');
			$requiresActiveGroup = str_contains($sql, 'g.active = 1');
			$requiresUndeletedGroup = str_contains($sql, 'g.deleted_at IS NULL');
			$projectsLinkedUser = str_contains($sql, 'l.wp_user_id AS linked_user_id')
				&& str_contains($sql, 'LEFT JOIN %i l ON l.participant_id = p.id');
			$rows = array();
			foreach ($this->participants as $participantId => $participant) {
				$groupId = (int) ($participant['group_id'] ?? 0);
				$group = $this->groups[$groupId] ?? null;
				$leaveDate = $participant['leave_date'] ?? null;
				if (
					! isset($allowedGroups[$groupId])
					|| ! is_array($group)
					|| ($requiresActiveParticipant && 1 !== (int) ($participant['active'] ?? 0))
					// The leave date is the inclusive last day: only a date before
					// the bound site date drops the person.
					|| (null !== $currentOn && null !== $leaveDate && (string) $leaveDate < $currentOn)
					|| ($requiresActiveGroup && 1 !== (int) ($group['active'] ?? 0))
					|| ($requiresUndeletedGroup && ! empty($group['deleted_at']))
				) {
					continue;
				}
				$linkedUserId = null;
				if ($projectsLinkedUser) {
					foreach ($this->links as $userId => $link) {
						if ($participantId === (string) ($link['participant_id'] ?? '')) {
							$linkedUserId = $userId;
							break;
						}
					}
				}
				$rows[] = array(
					'id'             => $participantId,
					'group_id'       => $groupId,
					'first_name'     => (string) $participant['first_name'],
					'last_name'      => (string) $participant['last_name'],
					'group_label'    => (string) $group['label'],
					'linked_user_id' => $linkedUserId,
				);
			}
			usort(
				$rows,
				static fn(array $left, array $right): int => array(
					$left['last_name'],
					$left['first_name'],
					$left['id'],
				) <=> array(
					$right['last_name'],
					$right['first_name'],
					$right['id'],
				)
			);
			return $rows;
		}
		return array();
	}

	public function query(string $query): int|false {
		$sql  = $this->sql($query);
		$args = $this->args($query);
		$this->queries[] = $sql;
		$this->queryArgs[] = $args;
		$this->last_error = '';
		if ('START TRANSACTION' === $sql) {
			$this->snapshot = array(
				'links'         => $this->links,
				'pairingGrants' => $this->pairingGrants,
				'devices'       => $this->devices,
				'auditRows'     => $this->auditRows,
			);
			return 0;
		}
		if ('COMMIT' === $sql) {
			$this->snapshot = null;
			return 0;
		}
		if ('ROLLBACK' === $sql) {
			if (is_array($this->snapshot)) {
				$this->links = $this->snapshot['links'];
				$this->pairingGrants = $this->snapshot['pairingGrants'];
				$this->devices = $this->snapshot['devices'];
				$this->auditRows = $this->snapshot['auditRows'];
			}
			$this->snapshot = null;
			return 0;
		}
		if (
			str_contains($sql, "WHERE mode = 'admin' AND wp_user_id = %d")
			&& str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_pairing_grants')
		) {
			$userId = (int) ($args[2] ?? 0);
			$changed = 0;
			foreach ($this->pairingGrants as &$grant) {
				if (
					'admin' === ($grant['mode'] ?? null)
					&& $userId === (int) ($grant['wp_user_id'] ?? 0)
					&& empty($grant['consumed_at'])
					&& empty($grant['revoked_at'])
				) {
					$grant['revoked_at'] = (string) ($args[1] ?? '');
					++$changed;
				}
			}
			unset($grant);
			return $changed;
		}
		if (
			str_contains($sql, "WHERE mode = 'admin' AND wp_user_id = %d")
			&& str_ends_with((string) ($args[0] ?? ''), 'clm_mobile_devices')
		) {
			if ($this->failAdminDeviceRevocation) {
				$this->last_error = 'forced administrator device revocation failure';
				return false;
			}
			$userId = (int) ($args[3] ?? 0);
			$changed = 0;
			foreach ($this->devices as &$device) {
				if (
					'admin' === ($device['mode'] ?? null)
					&& $userId === (int) ($device['wp_user_id'] ?? 0)
					&& empty($device['revoked_at'])
				) {
					$device['revoked_at'] = (string) ($args[1] ?? '');
					$device['updated_at'] = (string) ($args[2] ?? '');
					++$changed;
				}
			}
			unset($device);
			return $changed;
		}
		return 0;
	}

	/** @param array<string,mixed> $data @param list<string> $format */
	public function insert(string $table, array $data, array $format = array()): int|false {
		unset($format);
		$this->last_error = '';
		if (str_ends_with($table, 'clm_audit_log')) {
			if ($this->failAudit) {
				$this->last_error = 'forced audit failure';
				return false;
			}
			$this->auditRows[] = $data;
			return ++$this->insert_id;
		}
		if (str_ends_with($table, 'clm_user_links')) {
			if ($this->forceDuplicateLinkWrite) {
				$this->last_error = 'Duplicate entry for uniq_participant';
				return false;
			}
			$userId = (int) $data['wp_user_id'];
			foreach ($this->links as $otherUserId => $link) {
				if (
					$otherUserId !== $userId
					&& null !== $data['participant_id']
					&& $data['participant_id'] === ($link['participant_id'] ?? null)
				) {
					$this->last_error = 'Duplicate entry for uniq_participant';
					return false;
				}
			}
			$this->links[$userId] = $data;
			return 1;
		}
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $format = array(), array $whereFormat = array()): int|false {
		unset($format, $whereFormat);
		$this->last_error = '';
		if (! str_ends_with($table, 'clm_user_links')) {
			return 0;
		}
		if ($this->forceDuplicateLinkWrite) {
			$this->last_error = 'Duplicate entry for uniq_participant';
			return false;
		}
		$userId = (int) ($where['wp_user_id'] ?? 0);
		if (! isset($this->links[$userId])) {
			return 0;
		}
		foreach ($this->links as $otherUserId => $link) {
			if (
				$otherUserId !== $userId
				&& null !== ($data['participant_id'] ?? null)
				&& $data['participant_id'] === ($link['participant_id'] ?? null)
			) {
				$this->last_error = 'Duplicate entry for uniq_participant';
				return false;
			}
		}
		$this->links[$userId] = array_merge($this->links[$userId], $data);
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete(string $table, array $where, array $whereFormat = array()): int|false {
		unset($whereFormat);
		if (! str_ends_with($table, 'clm_user_links')) {
			return 0;
		}
		$userId = (int) ($where['wp_user_id'] ?? 0);
		if (! isset($this->links[$userId])) {
			return 0;
		}
		unset($this->links[$userId]);
		return 1;
	}

	private function sql(string $query): string {
		return $this->prepared[$query]['sql'] ?? $query;
	}

	/** @return array<int,mixed> */
	private function args(string $query): array {
		return $this->prepared[$query]['args'] ?? array();
	}

	/**
	 * Return the arguments bound to the placeholders between two SQL offsets.
	 *
	 * @param array<int,mixed> $args Prepared arguments, in placeholder order.
	 * @return list<mixed>
	 */
	private function boundBetween(string $sql, array $args, int $from, int $to): array {
		preg_match_all('/%[ids]/', $sql, $matches, PREG_OFFSET_CAPTURE);
		$bound = array();
		foreach ($matches[0] as $index => $match) {
			if ($match[1] < $from || $match[1] >= $to) {
				continue;
			}
			if (! array_key_exists($index, $args)) {
				throw new LogicException('Placeholder ' . ($index + 1) . ' (' . $match[0] . ') has no prepared argument.');
			}
			$bound[] = $args[$index];
		}
		return $bound;
	}

	/** @param array<string,mixed> $link @return array<string,mixed> */
	private function joinedLink(array $link): array {
		$participantId = (string) $link['participant_id'];
		$participant = $this->participants[$participantId] ?? array();
		$group = $this->groups[(int) ($participant['group_id'] ?? 0)] ?? array();
		return array(
			'id'                 => (string) $link['id'],
			'wp_user_id'         => (int) $link['wp_user_id'],
			'participant_id'     => $participantId,
			'updated_at'         => (string) $link['updated_at'],
			'group_id'           => $participant['group_id'] ?? null,
			'first_name'         => $participant['first_name'] ?? null,
			'last_name'          => $participant['last_name'] ?? null,
			'participant_active' => $participant['active'] ?? null,
			'group_label'        => $group['label'] ?? null,
			'group_active'       => $group['active'] ?? null,
			'group_deleted_at'   => $group['deleted_at'] ?? null,
		);
	}
}

/** Purpose-built wpdb double for the 1.0.27 duplicate-link preflight. */
final class UserLinkUpgradeWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public ?string $duplicate = null;
	/** @var list<string> */
	public array $queries = array();

	public function prepare(string $query, mixed ...$args): string {
		foreach ($args as $arg) {
			$query = (string) preg_replace('/%[is]/', (string) $arg, $query, 1);
		}
		return $query;
	}

	public function esc_like(string $value): string {
		return $value;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		$this->last_error = '';
		if (str_starts_with($query, 'SHOW TABLES LIKE')) {
			return 'wp_clm_user_links';
		}
		return $this->duplicate;
	}
}

final class UserParticipantLinksTest extends TestCase {
	private mixed $originalWpdb;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	/** @var array<int,bool> */
	private array $originalMemberships;
	private int $originalCurrentUserId;
	private string $originalSessionToken;
	private mixed $originalNow;
	private mixed $originalTimezone;
	private UserParticipantLinkWpdb $db;

	protected function setUp(): void {
		parent::setUp();
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->originalUsers = $GLOBALS['clm_test_users'];
		$this->originalMemberships = $GLOBALS['clm_test_site_memberships'];
		$this->originalCurrentUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalSessionToken = (string) $GLOBALS['clm_test_session_token'];
		$this->originalNow = $GLOBALS['clm_test_now'] ?? null;
		$this->originalTimezone = $GLOBALS['clm_test_timezone'] ?? null;

		$GLOBALS['clm_test_current_user_id'] = 100;
		$GLOBALS['clm_test_session_token'] = 'participant-link-browser-session';
		$GLOBALS['clm_test_users'] = array(
			100 => new WP_User(
				100,
				array(),
				array(
					Capabilities::MANAGE_ACCESS      => true,
					Capabilities::VIEW_GROUP_MEMBERS => true,
				)
			),
			200 => new WP_User(200),
			201 => new WP_User(201),
		);
		$GLOBALS['clm_test_site_memberships'] = array(
			100 => true,
			200 => true,
			201 => true,
		);

		$this->db = new UserParticipantLinkWpdb();
		$this->db->groups = array(
			1 => array('label' => 'Group 1', 'active' => 1, 'deleted_at' => null),
			2 => array('label' => 'Group 2', 'active' => 1, 'deleted_at' => null),
		);
		$this->db->participants = array(
			'participant-1' => array('group_id' => 1, 'first_name' => 'Jonah', 'last_name' => 'Rowan', 'active' => 1, 'leave_date' => null),
			'participant-2' => array('group_id' => 1, 'first_name' => 'Keith', 'last_name' => 'Kumar', 'active' => 1, 'leave_date' => null),
			'participant-3' => array('group_id' => 2, 'first_name' => 'Other', 'last_name' => 'Group', 'active' => 1, 'leave_date' => null),
			'participant-4' => array('group_id' => 1, 'first_name' => 'Inactive', 'last_name' => 'Person', 'active' => 0, 'leave_date' => null),
		);
		$this->db->userGroups = array(
			100 => array(1, 2),
			200 => array(1),
			201 => array(1),
		);
		$GLOBALS['wpdb'] = $this->db;
		$this->resetStaticState();
	}

	protected function tearDown(): void {
		$this->resetStaticState();
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_site_memberships'] = $this->originalMemberships;
		$GLOBALS['clm_test_current_user_id'] = $this->originalCurrentUserId;
		$GLOBALS['clm_test_session_token'] = $this->originalSessionToken;
		$GLOBALS['clm_test_now'] = $this->originalNow;
		$GLOBALS['clm_test_timezone'] = $this->originalTimezone;
		parent::tearDown();
	}

	public function test_schema_1_0_27_declares_a_unique_participant_link(): void {
		self::assertSame('1.0.95', Installer::SCHEMA_VERSION);
		$method = new ReflectionMethod(Installer::class, 'install_schema');
		try {
			$method->invoke(null);
			self::fail('The schema capture did not stop installation.');
		} catch (RuntimeException $error) {
			self::assertSame('clm-test-dbdelta-captured', $error->getMessage());
		}
		$statements = $GLOBALS['clm_test_dbdelta_queries'] ?? array();
		self::assertIsArray($statements);
		$userLinks = current(array_filter(
			$statements,
			static fn (string $sql): bool => str_contains($sql, 'CREATE TABLE wp_clm_user_links')
		));
		self::assertIsString($userLinks);
		self::assertStringContainsString('UNIQUE KEY uniq_wp_user (wp_user_id)', $userLinks);
		self::assertStringContainsString('UNIQUE KEY uniq_participant (participant_id)', $userLinks);
	}

	public function test_upgrade_preflight_refuses_ambiguous_existing_links(): void {
		$db = new UserLinkUpgradeWpdb();
		$db->duplicate = 'participant-1';
		$GLOBALS['wpdb'] = $db;
		$method = new ReflectionMethod(Installer::class, 'assert_user_link_uniqueness');

		try {
			$method->invoke(null, '1.0.26', false);
			self::fail('An ambiguous account-link upgrade was accepted.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('ambiguous', $error->getMessage());
		}
		self::assertCount(2, $db->queries);
		self::assertStringContainsString('HAVING COUNT(*) > 1', $db->queries[1]);

		$db->queries = array();
		$db->duplicate = null;
		$method->invoke(null, '1.0.26', false);
		self::assertCount(2, $db->queries);

		$db->queries = array();
		$method->invoke(null, '1.0.28', false);
		self::assertSame(array(), $db->queries);
	}

	public function test_link_relink_and_unlink_are_revisioned_audited_and_revoke_only_admin_identity(): void {
		$this->seedMobileIdentityRows(200);

		$linked = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-1',
				'expectedRevision' => null,
			)
		);

		self::assertIsArray($linked);
		self::assertSame('participant-1', $linked['participantId']);
		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $linked['revision']);
		self::assertSame('linked', $this->auditStatus(0));
		self::assertNotEmpty($this->db->pairingGrants[0]['revoked_at']);
		self::assertNull($this->db->pairingGrants[1]['revoked_at'], 'A participant grant created by this user must remain valid.');
		self::assertNull($this->db->pairingGrants[2]['revoked_at'], 'Another administrator must remain valid.');
		self::assertNotEmpty($this->db->devices[0]['revoked_at']);
		self::assertNull($this->db->devices[1]['revoked_at'], 'Participant devices must not be revoked by an account-link change.');
		self::assertNull($this->db->devices[2]['revoked_at'], 'Another administrator device must remain valid.');

		$relinked = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-2',
				'expectedRevision' => $linked['revision'],
			)
		);
		self::assertIsArray($relinked);
		self::assertSame('participant-2', $relinked['participantId']);
		self::assertNotSame($linked['revision'], $relinked['revision']);
		self::assertSame('relinked', $this->auditStatus(1));

		$unlinked = User_Links::update(
			200,
			array(
				'participantId'   => null,
				'expectedRevision' => $relinked['revision'],
			)
		);
		self::assertNull($unlinked);
		self::assertNull($this->db->links[200]['participant_id']);
		self::assertSame('unlinked', $this->auditStatus(2));
	}

	public function test_relink_locks_participants_before_a_single_table_link_lock_and_never_locks_a_join(): void {
		$linked = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-2',
				'expectedRevision' => null,
			)
		);
		self::assertIsArray($linked);
		$this->db->queries = array();
		$this->db->queryArgs = array();

		$relinked = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-1',
				'expectedRevision' => $linked['revision'],
			)
		);
		self::assertIsArray($relinked);

		$participantLocks = array();
		$participantLockIds = array();
		$groupReads = array();
		$linkLock = null;
		$projection = null;
		foreach ($this->db->queries as $index => $query) {
			if (str_contains($query, 'FOR UPDATE')) {
				self::assertStringNotContainsString('JOIN', $query, 'A locking read must not expand across joined tables.');
			}
			if (
				str_contains($query, 'SELECT id,group_id,first_name,last_name,active AS participant_active')
				&& str_contains($query, 'FOR UPDATE')
			) {
				$participantLocks[] = $index;
				$participantLockIds[] = (string) ($this->db->queryArgs[$index][1] ?? '');
			}
			if (str_contains($query, 'SELECT label AS group_label,active AS group_active')) {
				$groupReads[] = $index;
				self::assertStringNotContainsString(
					'FOR UPDATE',
					$query,
					'Group display reads must not recreate a participant-to-group lock edge.'
				);
			}
			if (
				str_contains($query, 'SELECT id,wp_user_id,participant_id,updated_at')
				&& str_contains($query, 'FOR UPDATE')
			) {
				$linkLock = $index;
				self::assertSame(1, substr_count($query, '%i'), 'The account-link lock must name only its own table.');
				self::assertStringNotContainsString(
					'participant_id IS NOT NULL',
					$query,
					'An existing unlinked tombstone must still be locked.'
				);
			}
			if (str_contains($query, 'SELECT p.group_id,p.first_name,p.last_name')) {
				$projection = $index;
				self::assertStringNotContainsString('FOR UPDATE', $query);
			}
		}

		self::assertCount(2, $participantLocks, 'Both the old and new participant rows must be locked.');
		self::assertSame(
			array('participant-1', 'participant-2'),
			$participantLockIds,
			'Participant locks must use one canonical ID order even when the relink request supplies the reverse order.'
		);
		self::assertCount(2, $groupReads, 'Each locked participant must have one non-locking group projection.');
		self::assertIsInt($linkLock, 'The user-link row or unique-index gap was not locked.');
		self::assertIsInt($projection, 'The participant display projection was not read.');
		self::assertTrue(max($participantLocks) < $linkLock, 'Participant rows must be locked before the user-link row.');
		self::assertTrue($linkLock < $projection, 'Display fields must be projected only after the user-link row is locked.');
	}

	public function test_linkable_participant_directory_executes_the_actor_group_boundary(): void {
		$this->db->links[201] = $this->storedLink(201, 'participant-2');
		$this->db->groups[3] = array(
			'label'      => 'Inactive Group',
			'active'     => 0,
			'deleted_at' => null,
		);
		$this->db->groups[4] = array(
			'label'      => 'Deleted Group',
			'active'     => 1,
			'deleted_at' => '2030-01-01 00:00:00',
		);
		$this->db->participants['participant-5'] = array(
			'group_id'  => 3,
			'first_name' => 'Inactive',
			'last_name'  => 'Group Member',
			'active'     => 1,
		);
		$this->db->participants['participant-6'] = array(
			'group_id'  => 4,
			'first_name' => 'Deleted',
			'last_name'  => 'Group Member',
			'active'     => 1,
		);
		$this->db->userGroups[100] = array(1, 3, 4);
		$this->resetAccessCache();

		$result = Oversight::linkable_participants();

		self::assertTrue($result['canLink']);
		self::assertSame(
			array('participant-2', 'participant-1'),
			array_column($result['participants'], 'id')
		);
		self::assertSame(201, $result['participants'][0]['linkedUserId']);
		self::assertNull($result['participants'][1]['linkedUserId']);
		foreach ($result['participants'] as $participant) {
			self::assertSame(
				array('id', 'displayName', 'groupId', 'groupLabel', 'linkedUserId'),
				array_keys($participant)
			);
		}
		$encoded = json_encode($result, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('participant-3', $encoded);
		self::assertStringNotContainsString('Other Group', $encoded);
		self::assertStringNotContainsString('Inactive Person', $encoded);
		self::assertStringNotContainsString('Inactive Group', $encoded);
		self::assertStringNotContainsString('Deleted Group', $encoded);
		self::assertSame(
			'access.participant_link_directory_view',
			$this->db->auditRows[array_key_last($this->db->auditRows)]['action_name']
		);

		$this->db->userGroups[100] = array();
		$this->resetAccessCache();
		$recoveryOnly = Oversight::linkable_participants();
		self::assertSame(
			array(
				'participants' => array(),
				'canLink'      => false,
			),
			$recoveryOnly
		);
	}

	public function test_access_user_directory_executes_out_of_scope_link_redaction(): void {
		$this->db->links[200] = $this->storedLink(200, 'participant-3');
		$this->db->userGroups[100] = array(1);
		$this->resetAccessCache();

		$result = Oversight::access_users();
		$target = current(
			array_filter(
				$result['users'],
				static fn(array $user): bool => 200 === $user['id']
			)
		);
		$storedLink = User_Links::for_user(200);

		self::assertIsArray($target);
		self::assertIsArray($storedLink);
		self::assertSame(
			array(
				'linked'        => true,
				'restricted'    => true,
				'revision'      => $storedLink['revision'],
				'participantId' => null,
				'displayName'   => null,
				'groupId'       => null,
				'groupLabel'    => null,
				'active'        => false,
			),
			$target['participantLink']
		);
		$encoded = json_encode($target['participantLink'], JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('participant-3', $encoded);
		self::assertStringNotContainsString('Other Group', $encoded);
		self::assertSame(
			'access.users_directory.view',
			$this->db->auditRows[array_key_last($this->db->auditRows)]['action_name']
		);
	}

	public function test_linkable_directory_leaves_out_people_past_their_last_day_and_keeps_today_and_later(): void {
		$this->setSiteToday('2030-01-01');
		// The leave date is the inclusive last day, and nothing clears the
		// Active tick when it passes.
		$this->db->participants['participant-1']['leave_date'] = '2030-01-01';
		$this->db->participants['participant-2']['leave_date'] = '2030-01-02';
		$this->db->participants['participant-7'] = array(
			'group_id'   => 1,
			'first_name' => 'Departed',
			'last_name'  => 'Publisher',
			'active'     => 1,
			'leave_date' => '2029-12-31',
		);
		$this->db->links[201] = $this->storedLink(201, 'participant-2');

		$result = Oversight::linkable_participants();

		self::assertTrue($result['canLink']);
		self::assertSame(
			array('participant-3', 'participant-2', 'participant-1'),
			array_column($result['participants'], 'id'),
			'No leave date, a later one and today stay listed; only a passed leave date drops someone.'
		);
		self::assertNull($result['participants'][0]['linkedUserId']);
		self::assertSame(201, $result['participants'][1]['linkedUserId']);
		self::assertNull($result['participants'][2]['linkedUserId']);
		foreach ($result['participants'] as $participant) {
			self::assertSame(
				array('id', 'displayName', 'groupId', 'groupLabel', 'linkedUserId'),
				array_keys($participant)
			);
		}
		$encoded = json_encode($result, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('participant-7', $encoded);
		self::assertStringNotContainsString('Departed', $encoded);

		$index = $this->lastQueryIndex('SELECT p.id,p.group_id,p.first_name,p.last_name,g.label AS group_label');
		self::assertStringContainsString('AND (p.leave_date IS NULL OR p.leave_date >= %s)', $this->db->queries[$index]);
		self::assertSame(
			array(1, 2, '2030-01-01'),
			array_slice($this->db->queryArgs[$index], 3),
			'The site date is bound after the group IDs.'
		);
		$audit = $this->db->auditRows[array_key_last($this->db->auditRows)];
		self::assertSame('access.participant_link_directory_view', $audit['action_name']);
		self::assertSame(3, json_decode((string) $audit['metadata'], true, 16, JSON_THROW_ON_ERROR)['count']);
	}

	public function test_an_account_linked_before_the_last_day_keeps_showing_its_link_while_the_directory_hides_them(): void {
		$this->setSiteToday('2030-01-01');
		// Both accounts were linked earlier. participant-1's last day has
		// passed with the Active tick still on; participant-2 leaves today.
		$this->db->participants['participant-1']['leave_date'] = '2029-12-31';
		$this->db->participants['participant-2']['leave_date'] = '2030-01-01';
		$this->db->links[200] = $this->storedLink(200, 'participant-1');
		$this->db->links[201] = $this->storedLink(201, 'participant-2');

		$links = array_column(Oversight::access_users()['users'], 'participantLink', 'id');

		foreach (
			array(
				200 => array('participant-1', 'Jonah Rowan'),
				201 => array('participant-2', 'Keith Kumar'),
			) as $userId => [$participantId, $displayName]
		) {
			$stored = User_Links::for_user($userId);
			self::assertIsArray($stored);
			$link = $links[$userId] ?? null;
			self::assertIsArray($link);
			self::assertSame(
				array('linked', 'restricted', 'revision', 'participantId', 'displayName', 'groupId', 'groupLabel', 'active'),
				array_keys($link)
			);
			self::assertTrue($link['linked'], "Account $userId lost its link.");
			self::assertFalse($link['restricted'], 'The console needs the identity to keep the current link selected.');
			self::assertSame($stored['revision'], $link['revision']);
			self::assertSame($participantId, $link['participantId']);
			self::assertSame($displayName, $link['displayName']);
			self::assertSame(1, $link['groupId']);
			self::assertSame('Group 1', $link['groupLabel']);
		}

		// The link directory leaves the person who has left out, which is why
		// the console offers that link as "currently linked but unavailable".
		$directory = array_column(Oversight::linkable_participants()['participants'], 'linkedUserId', 'id');
		self::assertArrayNotHasKey('participant-1', $directory);
		self::assertSame(201, $directory['participant-2'] ?? null);
	}

	public function test_saving_an_existing_link_to_someone_past_their_last_day_keeps_it_without_re_pairing(): void {
		$this->setSiteToday('2030-01-01');
		$this->db->participants['participant-1']['leave_date'] = '2029-12-31';
		$this->db->participants['participant-2']['leave_date'] = '2030-01-01';
		$this->db->links[200] = $this->storedLink(200, 'participant-1');
		$this->seedMobileIdentityRows(200);
		$stored = $this->db->links[200];
		$current = User_Links::for_user(200);
		self::assertIsArray($current);

		// The console's "currently linked but unavailable" option sends the
		// same participant with the current revision.
		$kept = Oversight::update_participant_link(
			200,
			array(
				'participantId'   => 'participant-1',
				'expectedRevision' => $current['revision'],
			)
		);

		self::assertTrue($kept['success']);
		self::assertFalse($kept['rePairRequired']);
		self::assertTrue($kept['participantLink']['linked']);
		self::assertSame('participant-1', $kept['participantLink']['participantId']);
		self::assertSame($current['revision'], $kept['participantLink']['revision']);
		self::assertSame($stored, $this->db->links[200]);
		self::assertSame(array(), $this->db->auditRows);
		self::assertNull($this->db->pairingGrants[0]['revoked_at'], 'Keeping the link must not end an administrator pairing.');
		self::assertNull($this->db->devices[0]['revoked_at'], 'Keeping the link must not disconnect an administrator phone.');

		// Moving the link to someone leaving today still works...
		$moved = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-2',
				'expectedRevision' => $current['revision'],
			)
		);
		self::assertIsArray($moved);
		self::assertSame('participant-2', $moved['participantId']);
		self::assertSame('relinked', $this->auditStatus(0));

		// ...but moving it back would be a new link to someone who has left.
		$this->assertLinkError(200, 'participant-1', 'participant_inactive', 409, $moved['revision']);
		self::assertSame('participant-2', $this->db->links[200]['participant_id']);
		self::assertCount(1, $this->db->auditRows);
	}

	public function test_unlinking_someone_past_their_last_day_still_works_and_they_cannot_be_linked_again(): void {
		$this->setSiteToday('2030-01-01');
		$this->db->participants['participant-1']['leave_date'] = '2029-12-31';
		$this->db->participants['participant-2']['leave_date'] = '2030-01-01';
		$this->db->links[200] = $this->storedLink(200, 'participant-1');
		$this->seedMobileIdentityRows(200);
		$current = User_Links::for_user(200);
		self::assertIsArray($current);

		self::assertNull(
			User_Links::update(
				200,
				array(
					'participantId'   => null,
					'expectedRevision' => $current['revision'],
				)
			)
		);
		self::assertNull($this->db->links[200]['participant_id']);
		self::assertSame('unlinked', $this->auditStatus(0));
		self::assertNotEmpty($this->db->devices[0]['revoked_at'], 'Removing the link disconnects the administrator phones that used it.');
		self::assertNull($this->db->devices[1]['revoked_at']);

		$this->assertLinkError(200, 'participant-1', 'participant_inactive');
		self::assertNull($this->db->links[200]['participant_id']);
		self::assertCount(1, $this->db->auditRows);

		$linked = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-2',
				'expectedRevision' => null,
			)
		);
		self::assertIsArray($linked);
		self::assertSame('participant-2', $linked['participantId']);
		self::assertSame('linked', $this->auditStatus(1));
	}

	public function test_a_new_link_to_someone_past_their_last_day_is_refused_while_today_still_links(): void {
		$this->setSiteToday('2030-01-01');
		$this->db->participants['participant-1']['leave_date'] = '2029-12-31';
		$this->db->participants['participant-2']['leave_date'] = '2030-01-01';
		$this->seedMobileIdentityRows(200);

		$this->assertLinkError(200, 'participant-1', 'participant_inactive');
		self::assertArrayNotHasKey(200, $this->db->links);
		self::assertSame(array(), $this->db->auditRows);
		self::assertNull($this->db->pairingGrants[0]['revoked_at']);
		self::assertNull($this->db->devices[0]['revoked_at']);
		self::assertContains('ROLLBACK', $this->db->queries);
		$lock = $this->lastQueryIndex('SELECT id,group_id,first_name,last_name,active AS participant_active');
		self::assertStringContainsString('leave_date', $this->db->queries[$lock]);
		self::assertStringContainsString('FOR UPDATE', $this->db->queries[$lock]);
		self::assertSame('participant-1', $this->db->queryArgs[$lock][1]);

		$linked = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-2',
				'expectedRevision' => null,
			)
		);
		self::assertIsArray($linked);
		self::assertSame('participant-2', $linked['participantId']);
		self::assertTrue($linked['active']);
		self::assertSame('linked', $this->auditStatus(0));
		self::assertNotEmpty($this->db->devices[0]['revoked_at']);
	}

	public function test_rest_link_update_executes_minimized_projection_and_noop_repair_semantics(): void {
		$linked = Oversight::update_participant_link(
			200,
			array(
				'participantId'   => 'participant-1',
				'expectedRevision' => null,
			)
		);

		self::assertTrue($linked['success']);
		self::assertSame(200, $linked['userId']);
		self::assertTrue($linked['rePairRequired']);
		self::assertSame(
			array(
				'linked',
				'restricted',
				'revision',
				'participantId',
				'displayName',
				'groupId',
				'groupLabel',
				'active',
			),
			array_keys($linked['participantLink'])
		);
		self::assertTrue($linked['participantLink']['linked']);
		self::assertFalse($linked['participantLink']['restricted']);
		self::assertSame('participant-1', $linked['participantLink']['participantId']);
		self::assertSame('Jonah Rowan', $linked['participantLink']['displayName']);
		self::assertSame(1, $linked['participantLink']['groupId']);
		self::assertSame('Group 1', $linked['participantLink']['groupLabel']);
		self::assertTrue($linked['participantLink']['active']);

		$unchanged = Oversight::update_participant_link(
			200,
			array(
				'participantId'   => 'participant-1',
				'expectedRevision' => $linked['participantLink']['revision'],
			)
		);
		self::assertFalse($unchanged['rePairRequired']);
		self::assertSame($linked['participantLink'], $unchanged['participantLink']);
	}

	public function test_restricted_participant_projection_executes_fail_closed_without_identity_fields(): void {
		$this->db->userGroups[200] = array(2);
		$link = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-3',
				'expectedRevision' => null,
			)
		);
		self::assertIsArray($link);

		$method = new ReflectionMethod(Oversight::class, 'participant_link_projection');
		$restricted = $method->invoke(null, $link, false);

		self::assertSame(
			array(
				'linked'        => true,
				'restricted'    => true,
				'revision'      => $link['revision'],
				'participantId' => null,
				'displayName'   => null,
				'groupId'       => null,
				'groupLabel'    => null,
				'active'        => false,
			),
			$restricted
		);
		$encoded = json_encode($restricted, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('participant-3', $encoded);
		self::assertStringNotContainsString('Other Group', $encoded);
	}

	public function test_stale_revision_cannot_overwrite_a_newer_link(): void {
		$linked = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-1',
				'expectedRevision' => null,
			)
		);
		self::assertIsArray($linked);

		try {
			User_Links::update(
				200,
				array(
					'participantId'   => 'participant-2',
					'expectedRevision' => null,
				)
			);
			self::fail('A stale participant-link revision overwrote the current identity.');
		} catch (Domain_Error $error) {
			self::assertSame('participant_link_changed', $error->error_code());
			self::assertSame(409, $error->status());
		}

		self::assertSame('participant-1', User_Links::for_user(200)['participantId']);
		self::assertCount(1, $this->db->auditRows);
	}

	public function test_aba_link_cycle_never_reuses_an_optimistic_revision_within_one_second(): void {
		$had_counter = array_key_exists('clm_test_uuid_counter', $GLOBALS);
		$counter = $GLOBALS['clm_test_uuid_counter'] ?? null;
		$GLOBALS['clm_test_uuid_counter'] = 1;
		try {
			$first = User_Links::update(
				200,
				array(
					'participantId'   => 'participant-1',
					'expectedRevision' => null,
				)
			);
			self::assertIsArray($first);
			User_Links::update(
				200,
				array(
					'participantId'   => null,
					'expectedRevision' => $first['revision'],
				)
			);
			$second = User_Links::update(
				200,
				array(
					'participantId'   => 'participant-1',
					'expectedRevision' => null,
				)
			);
			self::assertIsArray($second);
			self::assertSame($first['updatedAt'], $second['updatedAt']);
			self::assertNotSame($first['linkId'], $second['linkId']);
			self::assertNotSame($first['revision'], $second['revision']);
		} finally {
			if ($had_counter) {
				$GLOBALS['clm_test_uuid_counter'] = $counter;
			} else {
				unset($GLOBALS['clm_test_uuid_counter']);
			}
		}
	}

	public function test_inactive_out_of_scope_conflicting_and_nonmember_targets_fail_closed(): void {
		$this->assertLinkError(200, 'participant-4', 'participant_inactive');

		$this->db->userGroups[200] = array(1);
		$this->assertLinkError(200, 'participant-3', 'participant_link_scope');

		User_Links::update(
			201,
			array(
				'participantId'   => 'participant-2',
				'expectedRevision' => null,
			)
		);
		$this->assertLinkError(200, 'participant-2', 'participant_already_linked');

		$GLOBALS['clm_test_site_memberships'][200] = false;
		$this->assertLinkError(200, 'participant-1', 'not_found', 404);
	}

	public function test_actor_cannot_link_a_participant_outside_their_visible_groups(): void {
		$this->db->userGroups[100] = array(1);
		$this->db->userGroups[200] = array();
		$this->resetAccessCache();

		$this->assertLinkError(200, 'participant-3', 'group_forbidden', 403);
	}

	public function test_mandatory_audit_failure_rolls_back_the_link_and_skips_mobile_revocation(): void {
		$this->seedMobileIdentityRows(200);
		$this->db->failAudit = true;

		try {
			User_Links::update(
				200,
				array(
					'participantId'   => 'participant-1',
					'expectedRevision' => null,
				)
			);
			self::fail('A participant link committed without its mandatory audit event.');
		} catch (RuntimeException $error) {
			self::assertSame('The security audit trail is unavailable.', $error->getMessage());
		}

		self::assertArrayNotHasKey(200, $this->db->links);
		self::assertSame(array(), $this->db->auditRows);
		self::assertNull($this->db->pairingGrants[0]['revoked_at']);
		self::assertNull($this->db->devices[0]['revoked_at']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_mobile_revocation_failure_rolls_back_link_audit_and_partial_cleanup(): void {
		$this->seedMobileIdentityRows(200);
		$this->db->failAdminDeviceRevocation = true;

		try {
			User_Links::update(
				200,
				array(
					'participantId'   => 'participant-1',
					'expectedRevision' => null,
				)
			);
			self::fail('A participant link committed without completing administrator device revocation.');
		} catch (RuntimeException $error) {
			self::assertSame(
				'Administrator mobile devices could not be revoked after the participant link changed.',
				$error->getMessage()
			);
		}

		self::assertArrayNotHasKey(200, $this->db->links);
		self::assertSame(array(), $this->db->auditRows);
		self::assertNull($this->db->pairingGrants[0]['revoked_at']);
		self::assertNull($this->db->devices[0]['revoked_at']);
		self::assertContains('ROLLBACK', $this->db->queries);
	}

	public function test_database_uniqueness_race_is_reported_as_a_link_conflict(): void {
		$this->db->forceDuplicateLinkWrite = true;

		$this->assertLinkError(200, 'participant-1', 'participant_already_linked');
		self::assertArrayNotHasKey(200, $this->db->links);
		self::assertSame(array(), $this->db->auditRows);
	}

	public function test_admin_binding_matches_only_the_current_active_link(): void {
		self::assertTrue(User_Links::admin_binding_state(200, null)['matches']);
		self::assertFalse(User_Links::admin_binding_state(200, 'participant-1')['matches']);

		$linked = User_Links::update(
			200,
			array(
				'participantId'   => 'participant-1',
				'expectedRevision' => null,
			)
		);
		self::assertIsArray($linked);
		self::assertTrue(User_Links::admin_binding_state(200, 'participant-1')['matches']);
		self::assertFalse(User_Links::admin_binding_state(200, null)['matches']);
		self::assertFalse(User_Links::admin_binding_state(200, 'participant-2')['matches']);

		$this->db->participants['participant-1']['active'] = 0;
		self::assertFalse(User_Links::admin_binding_state(200, 'participant-1')['matches']);
	}

	public function test_unlinking_a_dangling_participant_never_records_group_zero(): void {
		$this->db->links[200] = $this->storedLink(200, 'missing-participant');
		$current = User_Links::for_user(200);
		self::assertIsArray($current);
		self::assertNull($current['groupId']);

		self::assertNull(
			User_Links::update(
				200,
				array(
					'participantId'   => null,
					'expectedRevision' => $current['revision'],
				)
			)
		);
		self::assertNull($this->db->auditRows[0]['actor_group_id']);
	}

	public function test_remove_for_user_erases_the_mapping_without_touching_other_users(): void {
		$this->db->links[200] = $this->storedLink(200, 'participant-1');
		$this->db->links[201] = $this->storedLink(201, 'participant-2');

		self::assertSame(array('changed' => true, 'verified' => true), User_Links::remove_for_user(200));
		self::assertArrayNotHasKey(200, $this->db->links);
		self::assertArrayHasKey(201, $this->db->links);
		self::assertSame(array('changed' => false, 'verified' => true), User_Links::remove_for_user(200));
	}

	private function assertLinkError(
		int $userId,
		?string $participantId,
		string $expectedCode,
		int $expectedStatus = 409,
		?string $expectedRevision = null
	): void {
		try {
			User_Links::update(
				$userId,
				array(
					'participantId'   => $participantId,
					'expectedRevision' => $expectedRevision,
				)
			);
			self::fail('The invalid participant link was accepted: ' . $expectedCode);
		} catch (Domain_Error $error) {
			self::assertSame($expectedCode, $error->error_code());
			self::assertSame($expectedStatus, $error->status());
		}
	}

	/** Return the index of the last logged query containing $needle. */
	private function lastQueryIndex(string $needle): int {
		for ($index = count($this->db->queries) - 1; $index >= 0; --$index) {
			if (str_contains($this->db->queries[$index], $needle)) {
				return $index;
			}
		}
		self::fail('No logged query contains: ' . $needle);
	}

	/** Pin the site clock so the congregation's today (site time) is $date. */
	private function setSiteToday(string $date): void {
		$GLOBALS['clm_test_timezone'] = 'UTC';
		$GLOBALS['clm_test_now'] = $date . ' 12:00:00';
		self::assertSame($date, Input::today());
	}

	private function auditStatus(int $index): string {
		$metadata = json_decode(
			(string) ($this->db->auditRows[$index]['metadata'] ?? ''),
			true,
			16,
			JSON_THROW_ON_ERROR
		);
		return (string) ($metadata['status'] ?? '');
	}

	private function seedMobileIdentityRows(int $userId): void {
		$this->db->pairingGrants = array(
			array('mode' => 'admin', 'wp_user_id' => $userId, 'created_by' => $userId, 'consumed_at' => null, 'revoked_at' => null),
			array('mode' => 'participant', 'wp_user_id' => null, 'created_by' => $userId, 'consumed_at' => null, 'revoked_at' => null),
			array('mode' => 'admin', 'wp_user_id' => 201, 'created_by' => 201, 'consumed_at' => null, 'revoked_at' => null),
		);
		$this->db->devices = array(
			array('mode' => 'admin', 'wp_user_id' => $userId, 'revoked_at' => null),
			array('mode' => 'participant', 'wp_user_id' => null, 'created_by' => $userId, 'revoked_at' => null),
			array('mode' => 'admin', 'wp_user_id' => 201, 'revoked_at' => null),
		);
	}

	/** @return array<string,mixed> */
	private function storedLink(int $userId, ?string $participantId): array {
		return array(
			'id'             => 'link-' . $userId,
			'wp_user_id'     => $userId,
			'participant_id' => $participantId,
			'legacy_email'   => null,
			'legacy_name'    => null,
			'created_at'     => '2030-01-01 12:00:00',
			'updated_at'     => '2030-01-01 12:00:00',
		);
	}

	private function resetStaticState(): void {
		$this->resetAccessCache();
		(new ReflectionProperty(Access::class, 'provisioning_lock_held'))->setValue(null, false);
		(new ReflectionProperty(Db::class, 'transaction_depth'))->setValue(null, 0);
		(new ReflectionProperty(Db::class, 'transaction_poison'))->setValue(null, null);
	}

	private function resetAccessCache(): void {
		(new ReflectionProperty(Access::class, 'group_cache'))->setValue(null, array());
	}
}
