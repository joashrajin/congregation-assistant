<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Rest\Oversight;
use PHPUnit\Framework\TestCase;

final class RoleProfilesWpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public int $mutationCount = 0;
	public int $insertCount = 0;
	public int $insert_id = 1;
	public string $last_error = '';
	public ?int $failInsertAt = null;
	public string $failGetColContaining = '';
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	/** @param list<array{id:int,public_id:string,label:string,display_order:int,setup_placeholder?:int,deleted_at?:?string}> $groups */
	/** @param array<int,list<int>> $userGroups */
	public function __construct(
		public array $groups,
		public array $userGroups = array()
	) {}

	public function prepare(string $query, mixed ...$args): string {
		$token = 'role_profiles_query_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	public function get_var(string $query): mixed {
		$prepared = $this->prepared[$query] ?? array('query' => $query, 'args' => array());
		if ('SELECT DATABASE()' === $prepared['query']) {
			return 'role_profiles_test';
		}
		if (str_contains($prepared['query'], 'GET_LOCK(') || str_contains($prepared['query'], 'RELEASE_LOCK(')) {
			return '1';
		}
		if (str_contains($prepared['query'], 'setup_placeholder = 0')) {
			return (string) count(
				array_filter(
					$this->groups,
					static fn (array $group): bool => 0 === (int) ($group['setup_placeholder'] ?? 0)
						&& null === ($group['deleted_at'] ?? null)
				)
			);
		}
		if (
			str_contains($prepared['query'], 'SELECT COUNT(*) FROM %i')
			&& 'wp_clm_overseer_groups' === (string) ($prepared['args'][0] ?? '')
		) {
			return (string) array_sum(array_map('count', $this->userGroups));
		}
		return null;
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$prepared = $this->prepared[$query] ?? array('query' => $query, 'args' => array());
		if ('' !== $this->failGetColContaining && str_contains($prepared['query'], $this->failGetColContaining)) {
			$this->last_error = 'Simulated scope query failure';
			return array();
		}
		if (str_contains($prepared['query'], 'SELECT og.group_id')) {
			$userId = (int) end($prepared['args']);
			if (array_key_exists($userId, $this->userGroups)) {
				return $this->userGroups[$userId];
			}
		}
		return array_map(static fn (array $group): int => $group['id'], $this->groups);
	}

	/** @return list<array{id:int,public_id:string,label:string,display_order:int,setup_placeholder?:int,deleted_at?:?string}> */
	public function get_results(string $query, mixed $output = null): array {
		unset($output);
		$prepared = $this->prepared[$query] ?? array('query' => $query, 'args' => array());
		return str_contains($prepared['query'], 'wp_clm_groups') ? $this->groups : array();
	}

	public function query(string $query): int {
		unset($query);
		++$this->mutationCount;
		return 0;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		++$this->mutationCount;
		++$this->insertCount;
		$this->inserts[] = array('table' => $table, 'data' => $data);
		if ($this->failInsertAt === $this->insertCount) {
			return false;
		}
		return 1;
	}

	/** @param array<string,mixed> $where @param list<string> $formats */
	public function delete(string $table, array $where, array $formats = array()): int {
		unset($table, $where, $formats);
		++$this->mutationCount;
		return 1;
	}
}

final class RoleProfilesTest extends TestCase {
	/** @var array<int,WP_User> */
	private array $previousUsers = array();
	private mixed $previousWpdb;
	private int $previousCurrentUserId;
	private string $previousSessionToken;
	private mixed $previousAuthCookieUserId;
	private bool $previousSsl;
	/** @var array<string,mixed> */
	private array $previousOptions = array();
	/** @var list<mixed> */
	private array $previousSessionDestructions = array();
	/** @var list<mixed> */
	private array $previousUserMetaUpdates = array();
	/** @var list<mixed> */
	private array $previousUserMetaDeletes = array();
	/** @var array<int,array<string,mixed>> */
	private array $previousUserMeta = array();
	private bool $previousUserMetaWriteFailure;
	private string $previousGetUsersError;
	/** @var array<int,array<string,bool>> */
	private array $previousUserCanOverrides = array();

	protected function setUp(): void {
		$this->previousUsers = $GLOBALS['clm_test_users'];
		$this->previousWpdb = $GLOBALS['wpdb'];
		$this->previousCurrentUserId = (int) ($GLOBALS['clm_test_current_user_id'] ?? 0);
		$this->previousSessionToken = (string) ($GLOBALS['clm_test_session_token'] ?? '');
		$this->previousAuthCookieUserId = $GLOBALS['clm_test_auth_cookie_user_id'] ?? null;
		$this->previousSsl = (bool) ($GLOBALS['clm_test_ssl'] ?? true);
		$this->previousOptions = (array) ($GLOBALS['clm_test_options'] ?? array());
		$this->previousSessionDestructions = (array) ($GLOBALS['clm_test_session_destructions'] ?? array());
		$this->previousUserMetaUpdates = (array) ($GLOBALS['clm_test_user_meta_updates'] ?? array());
		$this->previousUserMetaDeletes = (array) ($GLOBALS['clm_test_user_meta_deletes'] ?? array());
		$this->previousUserMeta = (array) ($GLOBALS['clm_test_user_meta'] ?? array());
		$this->previousUserMetaWriteFailure = (bool) ($GLOBALS['clm_test_user_meta_write_failure'] ?? false);
		$this->previousGetUsersError = (string) ($GLOBALS['clm_test_get_users_error'] ?? '');
		$this->previousUserCanOverrides = (array) ($GLOBALS['clm_test_user_can_overrides'] ?? array());
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_user_meta'] = array();
		$GLOBALS['clm_test_user_meta_write_failure'] = false;
		$GLOBALS['clm_test_get_users_error'] = '';
		$GLOBALS['clm_test_user_can_overrides'] = array();
		$GLOBALS['clm_test_session_destructions'] = array();
		$GLOBALS['clm_test_user_meta_updates'] = array();
		$GLOBALS['clm_test_user_meta_deletes'] = array();
		$GLOBALS['clm_test_get_users_calls'] = array();
		$GLOBALS['wpdb'] = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
				array('id' => 22, 'public_id' => 'group-b', 'label' => 'Group B', 'display_order' => 2),
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_users'] = $this->previousUsers;
		$GLOBALS['wpdb'] = $this->previousWpdb;
		$GLOBALS['clm_test_current_user_id'] = $this->previousCurrentUserId;
		$GLOBALS['clm_test_session_token'] = $this->previousSessionToken;
		$GLOBALS['clm_test_auth_cookie_user_id'] = $this->previousAuthCookieUserId;
		$GLOBALS['clm_test_ssl'] = $this->previousSsl;
		$GLOBALS['clm_test_options'] = $this->previousOptions;
		$GLOBALS['clm_test_session_destructions'] = $this->previousSessionDestructions;
		$GLOBALS['clm_test_user_meta_updates'] = $this->previousUserMetaUpdates;
		$GLOBALS['clm_test_user_meta_deletes'] = $this->previousUserMetaDeletes;
		$GLOBALS['clm_test_user_meta'] = $this->previousUserMeta;
		$GLOBALS['clm_test_user_meta_write_failure'] = $this->previousUserMetaWriteFailure;
		$GLOBALS['clm_test_get_users_error'] = $this->previousGetUsersError;
		$GLOBALS['clm_test_user_can_overrides'] = $this->previousUserCanOverrides;
		unset($GLOBALS['clm_test_get_users_calls']);
	}

	public function test_four_role_profiles_are_exact_and_mutually_distinct(): void {
		$assignable = Capabilities::assignable();
		self::assertCount(17, $assignable);
		self::assertCount(17, array_unique($assignable));
		// Shepherding belongs to the Coordinator profile only.
		self::assertContains(Capabilities::MANAGE_SHEPHERDING, Capabilities::coordinator_defaults());
		self::assertSame(
			array(
				Capabilities::ROLE_COORDINATOR,
				Capabilities::ROLE_SERVICE_OVERSEER,
				Capabilities::ROLE_SECRETARY,
				Capabilities::ROLE_GROUP_OVERSEER,
			),
			Capabilities::plugin_roles()
		);

		self::assertSame($assignable, Capabilities::coordinator_defaults());
		self::assertSame(
			array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::VIEW_GROUP_MEMBERS,
				Capabilities::MANAGE_FIELD_SERVICE,
				Capabilities::MANAGE_TERRITORIES,
				Capabilities::MANAGE_SERVICE_SCHEDULE,
			),
			Capabilities::service_overseer_defaults()
		);
		self::assertSame(
			array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::VIEW_GROUP_MEMBERS,
				Capabilities::MANAGE_GROUP_MEMBERS,
				Capabilities::MANAGE_FIELD_SERVICE,
				Capabilities::EXPORT_GROUP_DATA,
				Capabilities::VIEW_EMERGENCY,
				Capabilities::MANAGE_EMERGENCY,
				Capabilities::EXPORT_EMERGENCY,
				Capabilities::MANAGE_MEETING_PROGRAM,
				Capabilities::MANAGE_SERVICE_SCHEDULE,
			),
			Capabilities::secretary_defaults()
		);
		self::assertSame(
			array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::VIEW_GROUP_MEMBERS,
				Capabilities::MANAGE_FIELD_SERVICE,
			),
			Capabilities::overseer_defaults()
		);

		self::assertNotContains(Capabilities::MANAGE_MEETING_PROGRAM, Capabilities::service_overseer_defaults());
		self::assertNotContains(Capabilities::MANAGE_SUPPORT_ROSTER, Capabilities::service_overseer_defaults());
		self::assertNotContains(Capabilities::MANAGE_SUPPORT_ROSTER, Capabilities::secretary_defaults());
		self::assertNotContains(Capabilities::MANAGE_PUBLIC_TALKS, Capabilities::secretary_defaults());
		self::assertNotContains(Capabilities::MANAGE_TERRITORIES, Capabilities::secretary_defaults());
		foreach (array(Capabilities::service_overseer_defaults(), Capabilities::secretary_defaults(), Capabilities::overseer_defaults()) as $profile) {
			self::assertNotContains(Capabilities::MANAGE_SHEPHERDING, $profile);
		}
		self::assertNotContains('manage_options', Capabilities::coordinator_defaults());
		self::assertNotContains('administrator', Capabilities::coordinator_defaults());
	}

	public function test_only_congregation_wide_profiles_require_every_active_group(): void {
		self::assertTrue(Capabilities::role_requires_all_groups(Capabilities::ROLE_COORDINATOR));
		self::assertTrue(Capabilities::role_requires_all_groups(Capabilities::ROLE_SERVICE_OVERSEER));
		self::assertTrue(Capabilities::role_requires_all_groups(Capabilities::ROLE_SECRETARY));
		self::assertFalse(Capabilities::role_requires_all_groups(Capabilities::ROLE_GROUP_OVERSEER));
		self::assertFalse(Capabilities::role_requires_all_groups('administrator'));
	}

	public function test_role_installation_verifies_the_raw_persisted_wordpress_role_option(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/src/Capabilities.php');
		self::assertStringContainsString('return $installed && self::persisted_role_policy_matches();', $source);
		self::assertStringContainsString('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $source);
		self::assertStringContainsString('$wpdb->options', $source);
		self::assertStringContainsString('$roles->role_key', $source);
		self::assertStringContainsString('maybe_unserialize( $raw )', $source);
		self::assertStringContainsString('! array_key_exists( $capability, $stored ) || true !== $stored[ $capability ]', $source);
		self::assertStringContainsString('! $expected && array_key_exists( $capability, $stored )', $source);
	}

	public function test_uninstall_uses_the_verified_user_snapshot_without_offset_paging(): void {
		$method = new ReflectionMethod(Capabilities::class, 'uninstall');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode(
			'',
			array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)
		);

		self::assertStringContainsString('self::site_user_id_snapshot()', $source);
		self::assertStringContainsString('self::site_users_for_ids( $batch )', $source);
		self::assertStringNotContainsString("'paged'", $source);
	}

	public function test_administrator_bootstrap_grant_provisions_one_exact_coordinator_profile(): void {
		$user = new WP_User(
			499,
			array('administrator'),
			array(
				'administrator' => true,
				Capabilities::MANAGE_ACCESS => false,
			)
		);
		$GLOBALS['clm_test_users'][499] = $user;

		self::assertTrue(Capabilities::grant_bootstrap_user(499));

		self::assertSame(
			array(Capabilities::ROLE_COORDINATOR),
			array_values(array_intersect(Capabilities::plugin_roles(), $user->roles))
		);
		self::assertTrue($user->caps[Capabilities::ACCESS_CONSOLE]);
		self::assertTrue($user->caps[Capabilities::MANAGE_SECURITY]);
		self::assertTrue($user->caps[Capabilities::MANAGE_ACCESS]);
		self::assertFalse($user->caps[Capabilities::MANAGE_SETTINGS]);
		self::assertSame('1.0.20', get_user_meta(499, 'clm_role_policy_version', true));
	}

	public function test_service_and_group_overseers_are_territory_assignment_holders(): void {
		$service = new WP_User(
			501,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_TERRITORIES => true,
			)
		);
		$group = new WP_User(
			502,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_TERRITORIES => false,
			)
		);
		$secretaryWithStaleGrant = new WP_User(
			503,
			array(Capabilities::ROLE_SECRETARY),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_TERRITORIES => true,
			)
		);
		$multiRole = new WP_User(
			504,
			array(Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_SECRETARY),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_TERRITORIES => true,
			)
		);

		self::assertTrue(Capabilities::is_territory_overseer($service));
		self::assertTrue(Capabilities::is_territory_overseer($group));
		self::assertFalse(Capabilities::is_territory_overseer($secretaryWithStaleGrant));
		self::assertFalse(Capabilities::is_territory_overseer($multiRole));
	}

	public function test_upgrade_plan_migrates_legacy_profiles_without_promoting_recovery_admins(): void {
		$full = new WP_User(
			601,
			array(Capabilities::ROLE_GROUP_OVERSEER, Capabilities::ROLE_SERVICE_OVERSEER),
			array_fill_keys(Capabilities::assignable(), true)
		);
		$service = new WP_User(
			602,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_SERVICE_SCHEDULE => true,
			)
		);
		$recovery = new WP_User(
			603,
			array('administrator'),
			array(Capabilities::MANAGE_ACCESS => true)
		);
		$secretary = new WP_User(
			604,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
				Capabilities::MANAGE_MEETING_PROGRAM => true,
			)
		);
		$ambiguousExtra = new WP_User(
			605,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
				Capabilities::VIEW_AUDIT => true,
			)
		);
		$unprofiledDirect = new WP_User(
			606,
			array('subscriber'),
			array(
				'subscriber' => true,
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_SUPPORT_ROSTER => true,
			)
		);
		$unprofiledRole = new WP_User(607, array('delegated_clm'), array('delegated_clm' => true));
		$GLOBALS['clm_test_user_can_overrides'][607] = array(
			Capabilities::ACCESS_CONSOLE => true,
			Capabilities::MANAGE_SUPPORT_ROSTER => true,
		);
		$legacyAccessManager = new WP_User(
			608,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
				Capabilities::MANAGE_ACCESS => true,
			)
		);
		$administratorWithDirectRecoveryDeny = new WP_User(
			609,
			array('administrator'),
			array(
				'administrator' => true,
				Capabilities::MANAGE_ACCESS => false,
			)
		);
		$roleDerivedRecovery = new WP_User(
			610,
			array('administrator'),
			array('administrator' => true)
		);
		$GLOBALS['clm_test_user_can_overrides'][610][Capabilities::MANAGE_ACCESS] = true;
		$administratorGroupOverseerWithStaleRecovery = new WP_User(
			611,
			array('administrator', Capabilities::ROLE_GROUP_OVERSEER),
			array_merge(
				array_fill_keys(Capabilities::overseer_defaults(), true),
				array(
					'administrator' => true,
					Capabilities::ROLE_GROUP_OVERSEER => true,
					Capabilities::MANAGE_ACCESS => true,
				)
			)
		);
		$GLOBALS['clm_test_users'] = array(
			601 => $full,
			602 => $service,
			603 => $recovery,
			604 => $secretary,
			605 => $ambiguousExtra,
			606 => $unprofiledDirect,
			607 => $unprofiledRole,
			608 => $legacyAccessManager,
			609 => $administratorWithDirectRecoveryDeny,
			610 => $roleDerivedRecovery,
			611 => $administratorGroupOverseerWithStaleRecovery,
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertSame('ID', $GLOBALS['clm_test_get_users_calls'][0]['fields']);
		self::assertSame(-1, $GLOBALS['clm_test_get_users_calls'][0]['number']);
		self::assertArrayNotHasKey('paged', $GLOBALS['clm_test_get_users_calls'][0]);
		self::assertSame(array(601, 602, 603, 604, 605, 606, 607, 608, 609, 610, 611), $GLOBALS['clm_test_get_users_calls'][1]['include']);
		self::assertSame(
			array(
				601 => Capabilities::ROLE_COORDINATOR,
				602 => '',
				603 => '',
				604 => Capabilities::ROLE_GROUP_OVERSEER,
				605 => Capabilities::ROLE_GROUP_OVERSEER,
				606 => '',
				607 => '',
				608 => Capabilities::ROLE_COORDINATOR,
				609 => '',
				611 => Capabilities::ROLE_GROUP_OVERSEER,
			),
			array_column($plan, 'role', 'userId')
		);
		foreach ($plan as $item) {
			if ('' === $item['role']) {
				continue;
			}
			$added = array_diff(
				Capabilities::role_defaults($item['role']),
				$item['sourceEffectiveCapabilities']
			);
			if (array() !== $added) {
				self::assertSame(Capabilities::ROLE_COORDINATOR, $item['role']);
				self::assertContains(Capabilities::MANAGE_ACCESS, $item['sourceEffectiveCapabilities']);
				self::assertNotContains('administrator', $item['preservedRoles']);
			}
		}
		self::assertArrayNotHasKey(610, array_column($plan, 'role', 'userId'));
		self::assertSame(array(), Capabilities::role_policy_migration_plan('1.0.20', false));
		self::assertSame(array(), Capabilities::role_policy_migration_plan('0', true));
	}

	public function test_legacy_secretary_profile_migrates_to_the_expanded_secretary_role(): void {
		$GLOBALS['wpdb'] = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
			),
			array(618 => array(11))
		);
		$legacySecretary = array(
			Capabilities::ACCESS_CONSOLE,
			Capabilities::VIEW_GROUP_MEMBERS,
			Capabilities::MANAGE_GROUP_MEMBERS,
			Capabilities::MANAGE_FIELD_SERVICE,
			Capabilities::MANAGE_MEETING_PROGRAM,
		);
		$GLOBALS['clm_test_users'][618] = new WP_User(
			618,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array_fill_keys($legacySecretary, true)
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertSame(array(618 => Capabilities::ROLE_SECRETARY), array_column($plan, 'role', 'userId'));
		self::assertTrue(Capabilities::apply_role_policy_migration($plan));
		foreach (Capabilities::secretary_defaults() as $capability) {
			self::assertTrue(user_can($GLOBALS['clm_test_users'][618], $capability), $capability);
		}
	}

	public function test_existing_legacy_secretaries_gain_the_expanded_profile_on_upgrade(): void {
		$GLOBALS['wpdb'] = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
			),
			array(619 => array(11), 620 => array(11))
		);
		$legacySecretary = array(
			Capabilities::ACCESS_CONSOLE,
			Capabilities::VIEW_GROUP_MEMBERS,
			Capabilities::MANAGE_GROUP_MEMBERS,
			Capabilities::MANAGE_FIELD_SERVICE,
			Capabilities::MANAGE_MEETING_PROGRAM,
		);
		$GLOBALS['clm_test_users'] = array(
			619 => new WP_User(
				619,
				array(Capabilities::ROLE_SECRETARY),
				array_merge(
					array_fill_keys(Capabilities::all(), false),
					array_fill_keys($legacySecretary, true),
					array(Capabilities::ROLE_SECRETARY => true)
				)
			),
			620 => new WP_User(
				620,
				array(Capabilities::ROLE_GROUP_OVERSEER),
				array_merge(
					array_fill_keys(Capabilities::all(), false),
					array_fill_keys(Capabilities::overseer_defaults(), true),
					array(Capabilities::ROLE_GROUP_OVERSEER => true)
				)
			),
		);
		$expand = new ReflectionMethod(Capabilities::class, 'expand_legacy_secretary_profiles');

		self::assertTrue($expand->invoke(null, '1.0.44', false));
		foreach (Capabilities::secretary_defaults() as $capability) {
			self::assertTrue(user_can($GLOBALS['clm_test_users'][619], $capability), $capability);
		}
		self::assertFalse(user_can($GLOBALS['clm_test_users'][619], Capabilities::MANAGE_TERRITORIES));
		self::assertFalse(user_can($GLOBALS['clm_test_users'][620], Capabilities::MANAGE_MEETING_PROGRAM));
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions'] ?? array());
		self::assertContains(
			'access.secretary_profile_expanded',
			array_map(static fn (array $insert): mixed => $insert['data']['action_name'] ?? null, $GLOBALS['wpdb']->inserts)
		);
	}

	public function test_accounts_persisted_before_shepherding_keep_their_exact_profiles_after_the_1_0_64_step(): void {
		self::assertSame('1.0.20', (new ReflectionClassConstant(Capabilities::class, 'ROLE_POLICY_VERSION'))->getValue(), 'The role policy itself does not change.');
		$legacy = static function (int $id, string $role): WP_User {
			$caps = array_fill_keys(array_values(array_diff(Capabilities::all(), array(Capabilities::MANAGE_SHEPHERDING))), false);
			foreach (array_diff(Capabilities::role_defaults($role), array(Capabilities::MANAGE_SHEPHERDING)) as $capability) {
				$caps[$capability] = true;
			}
			return new WP_User($id, array($role), $caps + array($role => true));
		};
		$GLOBALS['clm_test_users'] = array(
			901 => $legacy(901, Capabilities::ROLE_COORDINATOR),
			902 => $legacy(902, Capabilities::ROLE_SECRETARY),
			903 => $legacy(903, Capabilities::ROLE_SERVICE_OVERSEER),
			904 => $legacy(904, Capabilities::ROLE_GROUP_OVERSEER),
			905 => new WP_User(905, array('subscriber'), array_fill_keys(array_values(array_diff(Capabilities::all(), array(Capabilities::MANAGE_SHEPHERDING))), false)),
			906 => new WP_User(906, array('subscriber'), array()),
			907 => new WP_User(907, array('administrator'), array()),
		);
		$users = $GLOBALS['clm_test_users'];
		// Before the step the new capability has no stored key, so no account matches its exact profile.
		self::assertNull(Capabilities::exact_connect_link_role($users[901]));
		self::assertNull(Capabilities::exact_messaging_role($users[903]));
		self::assertNull(Capabilities::exact_mobile_territory_role($users[904]));

		$step = new ReflectionMethod(Capabilities::class, 'add_shepherding_capability_keys');
		self::assertTrue($step->invoke(null, '1.0.63', false));

		self::assertTrue($users[901]->caps[Capabilities::MANAGE_SHEPHERDING]);
		foreach (array(902, 903, 904, 905) as $id) {
			self::assertFalse($users[$id]->caps[Capabilities::MANAGE_SHEPHERDING], (string) $id);
		}
		self::assertArrayNotHasKey(Capabilities::MANAGE_SHEPHERDING, $users[906]->caps, 'Unmanaged accounts get no key.');
		self::assertArrayNotHasKey(Capabilities::MANAGE_SHEPHERDING, $users[907]->caps, 'Administrator recovery gets no key.');
		$exact = new ReflectionMethod(Capabilities::class, 'user_has_exact_profile');
		self::assertTrue($exact->invoke(null, $users[901], Capabilities::ROLE_COORDINATOR));
		self::assertTrue($exact->invoke(null, $users[902], Capabilities::ROLE_SECRETARY));
		self::assertTrue($exact->invoke(null, $users[903], Capabilities::ROLE_SERVICE_OVERSEER));
		self::assertTrue($exact->invoke(null, $users[904], Capabilities::ROLE_GROUP_OVERSEER));
		self::assertTrue((new ReflectionMethod(Capabilities::class, 'user_has_exact_deactivated_profile'))->invoke(null, $users[905]));
		self::assertSame(Capabilities::ROLE_COORDINATOR, Capabilities::exact_connect_link_role($users[901]));
		self::assertSame(Capabilities::ROLE_SECRETARY, Capabilities::exact_connect_link_role($users[902]));
		self::assertSame(Capabilities::ROLE_COORDINATOR, Capabilities::exact_messaging_role($users[901]));
		self::assertSame(Capabilities::ROLE_SECRETARY, Capabilities::exact_messaging_role($users[902]));
		self::assertSame(Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::exact_messaging_role($users[903]));
		self::assertSame(Capabilities::ROLE_COORDINATOR, Capabilities::exact_mobile_territory_role($users[901]));
		self::assertSame(Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::exact_mobile_territory_role($users[903]));
		self::assertSame(Capabilities::ROLE_GROUP_OVERSEER, Capabilities::exact_mobile_territory_role($users[904]));
		self::assertSame(Capabilities::ROLE_COORDINATOR, Capabilities::exact_congregation_wide_role($users[901]));
		self::assertTrue(user_can($users[901], Capabilities::MANAGE_SHEPHERDING));
		self::assertFalse(user_can($users[902], Capabilities::MANAGE_SHEPHERDING));
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions'] ?? array(), 'Sessions and phones are kept.');
		$actions = array_map(static fn (array $insert): mixed => $insert['data']['action_name'] ?? null, $GLOBALS['wpdb']->inserts);
		self::assertSame(array('access.shepherding_capability_added'), $actions);

		// The step runs once: a current or fresh site is left alone.
		$users[902]->caps[Capabilities::MANAGE_SHEPHERDING] = true;
		self::assertTrue($step->invoke(null, '1.0.64', false));
		self::assertTrue($step->invoke(null, '0', true));
		self::assertTrue($users[902]->caps[Capabilities::MANAGE_SHEPHERDING]);
		self::assertCount(1, $GLOBALS['wpdb']->inserts);
	}

	public function test_a_pre_1_0_45_secretary_is_expanded_on_the_full_upgrade_to_1_0_64(): void {
		$GLOBALS['wpdb'] = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
			),
			array(931 => array(11), 932 => array(11))
		);
		$previousRoles = $GLOBALS['clm_test_wp_roles'] ?? null;
		$GLOBALS['clm_test_wp_roles'] = new WP_Roles();
		$GLOBALS['clm_test_wp_roles']->roles = array(
			'administrator' => array('name' => 'Administrator', 'capabilities' => array('read' => true)),
			'subscriber' => array('name' => 'Subscriber', 'capabilities' => array('read' => true)),
		);
		// Every key an account persisted before schema 1.0.64: all() without the shepherding one.
		$before = array_values(array_diff(Capabilities::all(), array(Capabilities::MANAGE_SHEPHERDING)));
		$legacySecretary = array(
			Capabilities::ACCESS_CONSOLE,
			Capabilities::VIEW_GROUP_MEMBERS,
			Capabilities::MANAGE_GROUP_MEMBERS,
			Capabilities::MANAGE_FIELD_SERVICE,
			Capabilities::MANAGE_MEETING_PROGRAM,
		);
		$GLOBALS['clm_test_users'] = array(
			931 => new WP_User(
				931,
				array(Capabilities::ROLE_SECRETARY),
				array_merge(array_fill_keys($before, false), array_fill_keys($legacySecretary, true), array(Capabilities::ROLE_SECRETARY => true))
			),
			932 => new WP_User(
				932,
				array(Capabilities::ROLE_COORDINATOR),
				array_merge(
					array_fill_keys($before, false),
					array_fill_keys(array_diff(Capabilities::coordinator_defaults(), array(Capabilities::MANAGE_SHEPHERDING)), true),
					array(Capabilities::ROLE_COORDINATOR => true)
				)
			),
		);
		$GLOBALS['clm_test_options'][Installer::DB_VERSION_OPTION] = '1.0.44';
		try {
			self::assertTrue(Capabilities::install_and_migrate_role_policy('1.0.44', false));

			$secretary = $GLOBALS['clm_test_users'][931];
			$exact = new ReflectionMethod(Capabilities::class, 'user_has_exact_profile');
			self::assertTrue($exact->invoke(null, $secretary, Capabilities::ROLE_SECRETARY), 'The legacy Secretary got the current profile.');
			self::assertFalse($secretary->caps[Capabilities::MANAGE_SHEPHERDING]);
			foreach (Capabilities::secretary_defaults() as $capability) {
				self::assertTrue(user_can($secretary, $capability), $capability);
			}
			self::assertSame(Capabilities::ROLE_SECRETARY, Capabilities::exact_connect_link_role($secretary));
			self::assertSame(Capabilities::ROLE_SECRETARY, Capabilities::exact_messaging_role($secretary));
			$coordinator = $GLOBALS['clm_test_users'][932];
			self::assertTrue($coordinator->caps[Capabilities::MANAGE_SHEPHERDING]);
			self::assertTrue($exact->invoke(null, $coordinator, Capabilities::ROLE_COORDINATOR));
			self::assertSame(Capabilities::ROLE_COORDINATOR, Capabilities::exact_mobile_territory_role($coordinator));
			$actions = array_map(static fn (array $insert): mixed => $insert['data']['action_name'] ?? null, $GLOBALS['wpdb']->inserts);
			self::assertSame(array('access.shepherding_capability_added', 'access.secretary_profile_expanded'), $actions);
			self::assertSame(array(), $GLOBALS['clm_test_session_destructions'] ?? array(), 'Sessions and phones are kept.');
			// The installed Secretary role is the current one, with no shepherding.
			$role = get_role(Capabilities::ROLE_SECRETARY);
			self::assertInstanceOf(WP_Role::class, $role);
			self::assertArrayNotHasKey(Capabilities::MANAGE_SHEPHERDING, $role->capabilities);
			self::assertTrue($role->capabilities[Capabilities::MANAGE_MEETING_PROGRAM]);
		} finally {
			$GLOBALS['clm_test_wp_roles'] = $previousRoles;
		}
	}

	public function test_complete_wide_profiles_migrate_only_with_every_active_group(): void {
		$db = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
				array('id' => 22, 'public_id' => 'group-b', 'label' => 'Group B', 'display_order' => 2),
			),
			array(
				620 => array(11, 22),
				621 => array(11, 22),
				622 => array(11),
				623 => array(),
			)
		);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_users'] = array(
			620 => new WP_User(
				620,
				array(Capabilities::ROLE_SERVICE_OVERSEER),
				array_fill_keys(Capabilities::service_overseer_defaults(), true)
			),
			621 => new WP_User(
				621,
				array(Capabilities::ROLE_GROUP_OVERSEER),
				array_fill_keys(Capabilities::secretary_defaults(), true)
			),
			622 => new WP_User(
				622,
				array(Capabilities::ROLE_SERVICE_OVERSEER),
				array_fill_keys(Capabilities::service_overseer_defaults(), true)
			),
			623 => new WP_User(
				623,
				array(Capabilities::ROLE_SERVICE_OVERSEER),
				array_fill_keys(Capabilities::service_overseer_defaults(), true)
			),
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertSame(
			array(
				620 => Capabilities::ROLE_SERVICE_OVERSEER,
				621 => Capabilities::ROLE_SECRETARY,
				622 => Capabilities::ROLE_GROUP_OVERSEER,
				623 => '',
			),
			array_column($plan, 'role', 'userId')
		);
		foreach ($plan as $item) {
			self::assertSame(
				array(),
				array_diff(
					'' === $item['role'] ? array() : Capabilities::role_defaults($item['role']),
					$item['sourceEffectiveCapabilities']
				),
				'Migration must not add a profile capability for user ' . $item['userId']
			);
		}
	}

	public function test_empty_first_run_migration_preserves_only_the_marked_full_administrator_as_coordinator(): void {
		$GLOBALS['wpdb'] = new RoleProfilesWpdb(array());
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = array(
			'user_id' => 612,
			'status' => 'awaiting_actor',
		);
		$GLOBALS['clm_test_users'] = array(
			612 => new WP_User(
				612,
				array('administrator'),
				array_merge(
					array('administrator' => true),
					array_fill_keys(Capabilities::assignable(), true)
				)
			),
			613 => new WP_User(
				613,
				array(Capabilities::ROLE_SERVICE_OVERSEER),
				array_fill_keys(Capabilities::service_overseer_defaults(), true)
			),
			614 => new WP_User(
				614,
				array(Capabilities::ROLE_SECRETARY),
				array_fill_keys(Capabilities::secretary_defaults(), true)
			),
			615 => new WP_User(
				615,
				array(Capabilities::ROLE_GROUP_OVERSEER),
				array_fill_keys(Capabilities::overseer_defaults(), true)
			),
			616 => new WP_User(
				616,
				array('administrator'),
				array_merge(
					array('administrator' => true),
					array_fill_keys(Capabilities::assignable(), true)
				)
			),
		);
		$GLOBALS['clm_test_user_can_overrides'][616][Capabilities::MANAGE_ACCESS] = true;

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertSame(
			array(
				612 => Capabilities::ROLE_COORDINATOR,
				613 => '',
				614 => '',
				615 => '',
				616 => '',
			),
			array_column($plan, 'role', 'userId')
		);
		self::assertTrue(
			Capabilities::apply_role_policy_migration($plan),
			wp_json_encode($GLOBALS['wpdb']->inserts)
		);
		self::assertSame(
			array(Capabilities::ROLE_COORDINATOR),
			array_values(
				array_intersect(
					Capabilities::plugin_roles(),
					$GLOBALS['clm_test_users'][612]->roles
				)
			)
		);
		foreach (array(613, 614, 615, 616) as $userId) {
			self::assertSame(
				array(),
				array_intersect(Capabilities::plugin_roles(), $GLOBALS['clm_test_users'][$userId]->roles)
			);
		}
		self::assertSame(array(), Capabilities::role_policy_migration_plan('1.0.19', false));
	}

	public function test_pristine_placeholder_groups_do_not_erase_the_marked_bootstrap_coordinator(): void {
		$GLOBALS['wpdb'] = new RoleProfilesWpdb(
			array(
				array(
					'id' => 77,
					'public_id' => 'setup-placeholder',
					'label' => 'Setup placeholder',
					'display_order' => 1,
					'setup_placeholder' => 1,
				),
			),
			array(617 => array())
		);
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = array(
			'user_id' => 617,
			'status' => 'awaiting_actor',
		);
		$GLOBALS['clm_test_users'][617] = new WP_User(
			617,
			array('administrator'),
			array_merge(
				array('administrator' => true),
				array_fill_keys(Capabilities::assignable(), true)
			)
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertCount(1, $plan);
		self::assertSame(Capabilities::ROLE_COORDINATOR, $plan[0]['role']);
		self::assertSame(array(), $plan[0]['sourceGroups']);
		self::assertSame(array(77), $plan[0]['activeGroups']);
		self::assertTrue(Capabilities::apply_role_policy_migration($plan));
		self::assertSame(array(), Capabilities::role_policy_migration_plan('1.0.19', false));
	}

	public function test_raw_legacy_role_keys_survive_missing_external_role_definitions_only_with_covered_profiles(): void {
		$GLOBALS['wpdb'] = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
				array('id' => 22, 'public_id' => 'group-b', 'label' => 'Group B', 'display_order' => 2),
			),
			array(
				624 => array(11),
				625 => array(11, 22),
				626 => array(11),
			)
		);
		$GLOBALS['clm_test_users'] = array(
			624 => new WP_User(
				624,
				array(),
				array_merge(
					array(Capabilities::ROLE_GROUP_OVERSEER => true),
					array_fill_keys(Capabilities::overseer_defaults(), true)
				)
			),
			625 => new WP_User(
				625,
				array(),
				array_merge(
					array(Capabilities::ROLE_SERVICE_OVERSEER => true),
					array_fill_keys(Capabilities::service_overseer_defaults(), true)
				)
			),
			626 => new WP_User(
				626,
				array(),
				array(Capabilities::ROLE_GROUP_OVERSEER => true)
			),
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertSame(
			array(
				624 => Capabilities::ROLE_GROUP_OVERSEER,
				625 => Capabilities::ROLE_SERVICE_OVERSEER,
				626 => '',
			),
			array_column($plan, 'role', 'userId')
		);
		self::assertSame(array(Capabilities::ROLE_GROUP_OVERSEER), $plan[0]['sourceRoles']);
		self::assertSame(array(Capabilities::ROLE_SERVICE_OVERSEER), $plan[1]['sourceRoles']);
		self::assertSame(array(Capabilities::ROLE_GROUP_OVERSEER), $plan[2]['sourceRoles']);
	}

	public function test_pending_promotion_and_completed_marker_drift_are_revalidated(): void {
		$GLOBALS['clm_test_users'] = array(
			630 => new WP_User(
				630,
				array(Capabilities::ROLE_GROUP_OVERSEER),
				array_merge(
					array_fill_keys(Capabilities::overseer_defaults(), true),
					array(Capabilities::MANAGE_MEETING_PROGRAM => true)
				)
			),
			631 => new WP_User(
				631,
				array(Capabilities::ROLE_GROUP_OVERSEER),
				array_merge(
					array_fill_keys(Capabilities::overseer_defaults(), true),
					array(Capabilities::VIEW_AUDIT => true)
				)
			),
		);
		$GLOBALS['clm_test_user_meta'][630]['clm_role_policy_pending'] = Capabilities::ROLE_SECRETARY;
		$GLOBALS['clm_test_user_meta'][631]['clm_role_policy_version'] = '1.0.20';

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertSame(
			array(
				630 => '',
				631 => Capabilities::ROLE_GROUP_OVERSEER,
			),
			array_column($plan, 'role', 'userId')
		);
		self::assertTrue($plan[0]['rewrite']);
		self::assertTrue($plan[1]['rewrite']);
	}

	public function test_scope_change_between_plan_and_apply_aborts_before_access_mutation(): void {
		$db = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
				array('id' => 22, 'public_id' => 'group-b', 'label' => 'Group B', 'display_order' => 2),
			),
			array(640 => array(11, 22))
		);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_users'][640] = new WP_User(
			640,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array_fill_keys(Capabilities::secretary_defaults(), true)
		);
		$originalRoles = $GLOBALS['clm_test_users'][640]->roles;
		$originalCaps = $GLOBALS['clm_test_users'][640]->caps;

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertSame(Capabilities::ROLE_SECRETARY, $plan[0]['role']);
		$db->userGroups[640] = array(11);

		self::assertFalse(Capabilities::apply_role_policy_migration($plan));
		self::assertSame($originalRoles, $GLOBALS['clm_test_users'][640]->roles);
		self::assertSame($originalCaps, $GLOBALS['clm_test_users'][640]->caps);
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions']);
		self::assertCount(1, $db->inserts);
		self::assertSame('access.role_policy_migration_failed', $db->inserts[0]['data']['action_name']);
		self::assertSame('failure', $db->inserts[0]['data']['outcome']);
	}

	public function test_role_derived_capability_change_between_plan_and_apply_aborts(): void {
		$user = new WP_User(
			641,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array(Capabilities::ROLE_GROUP_OVERSEER => true)
		);
		$user->allcaps = array_merge(
			array(Capabilities::ROLE_GROUP_OVERSEER => true),
			array_fill_keys(Capabilities::overseer_defaults(), true)
		);
		$GLOBALS['clm_test_users'][641] = $user;
		$original_roles = $user->roles;
		$original_caps  = $user->caps;

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertCount(1, $plan);
		self::assertSame(Capabilities::ROLE_GROUP_OVERSEER, $plan[0]['role']);
		self::assertContains(Capabilities::VIEW_GROUP_MEMBERS, $plan[0]['sourceEffectiveCapabilities']);

		$user->allcaps[Capabilities::VIEW_GROUP_MEMBERS] = false;

		self::assertFalse(Capabilities::apply_role_policy_migration($plan));
		self::assertSame($original_roles, $user->roles);
		self::assertSame($original_caps, $user->caps);
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions']);
		$db = $GLOBALS['wpdb'];
		self::assertInstanceOf(RoleProfilesWpdb::class, $db);
		self::assertCount(1, $db->inserts);
		self::assertSame('access.role_policy_migration_failed', $db->inserts[0]['data']['action_name']);
		$metadata = json_decode((string) $db->inserts[0]['data']['metadata'], true, 32, JSON_THROW_ON_ERROR);
		self::assertSame('source_changed', $metadata['stage']);
	}

	public function test_incomplete_service_and_empty_plugin_profiles_are_deactivated_without_new_access(): void {
		$GLOBALS['clm_test_users'] = array(
			650 => new WP_User(
				650,
				array(Capabilities::ROLE_SERVICE_OVERSEER),
				array(
					Capabilities::ACCESS_CONSOLE => true,
					Capabilities::MANAGE_SERVICE_SCHEDULE => true,
				)
			),
			651 => new WP_User(
				651,
				array(Capabilities::ROLE_GROUP_OVERSEER),
				array(Capabilities::ROLE_GROUP_OVERSEER => true)
			),
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertSame(array(650 => '', 651 => ''), array_column($plan, 'role', 'userId'));
		self::assertTrue(Capabilities::apply_role_policy_migration($plan));

		foreach (array(650, 651) as $userId) {
			$user = $GLOBALS['clm_test_users'][$userId];
			self::assertSame(array(), array_intersect(Capabilities::plugin_roles(), $user->roles));
			foreach (Capabilities::assignable() as $capability) {
				self::assertFalse(user_can($user, $capability), $userId . ' ' . $capability);
			}
			self::assertSame('1.0.20', get_user_meta($userId, 'clm_role_policy_version', true));
		}
		self::assertCount(2, $GLOBALS['clm_test_session_destructions']);
	}

	public function test_explicitly_denied_legacy_profile_is_journaled_before_schema_completion(): void {
		$GLOBALS['clm_test_users'][652] = new WP_User(
			652,
			array('subscriber'),
			array_merge(
				array('subscriber' => true),
				array_fill_keys(Capabilities::all(), false)
			)
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertCount(1, $plan);
		self::assertSame(652, $plan[0]['userId']);
		self::assertSame('', $plan[0]['role']);
		self::assertFalse($plan[0]['rewrite']);
		self::assertSame(array(), $plan[0]['sourceCapabilities']);
		self::assertTrue(Capabilities::apply_role_policy_migration($plan));
		self::assertSame('1.0.20', get_user_meta(652, 'clm_role_policy_version', true));
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions']);
		self::assertSame(array(), Capabilities::role_policy_migration_plan('1.0.19', false));
	}

	public function test_false_raw_legacy_role_key_is_scrubbed_after_missing_definition_is_prepared(): void {
		$GLOBALS['clm_test_users'][653] = new WP_User(
			653,
			array(),
			array(Capabilities::ROLE_GROUP_OVERSEER => false)
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertCount(1, $plan);
		self::assertSame(653, $plan[0]['userId']);
		self::assertSame('', $plan[0]['role']);
		self::assertSame(array(), $plan[0]['sourceRoles']);
		self::assertTrue($plan[0]['rewrite']);

		// Simulate WordPress recognizing the false raw key after the missing
		// legacy role definition is introduced between planning and apply.
		$GLOBALS['clm_test_users'][653]->roles = array(Capabilities::ROLE_GROUP_OVERSEER);
		self::assertTrue(Capabilities::apply_role_policy_migration($plan));
		self::assertSame(array(), $GLOBALS['clm_test_users'][653]->roles);
		self::assertArrayNotHasKey(Capabilities::ROLE_GROUP_OVERSEER, $GLOBALS['clm_test_users'][653]->caps);
		self::assertSame('1.0.20', get_user_meta(653, 'clm_role_policy_version', true));
	}

	public function test_final_reconciliation_scan_rejects_a_new_unjournaled_managed_user(): void {
		$GLOBALS['clm_test_users'][660] = new WP_User(
			660,
			array('subscriber'),
			array('subscriber' => true)
		);
		$scan = new ReflectionMethod(Capabilities::class, 'role_policy_users_are_reconciled');
		self::assertTrue($scan->invoke(null));

		$GLOBALS['clm_test_users'][661] = new WP_User(
			661,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array_merge(
				array(Capabilities::ROLE_GROUP_OVERSEER => true),
				array_fill_keys(Capabilities::overseer_defaults(), true)
			)
		);
		self::assertFalse($scan->invoke(null));
	}

	public function test_upgrade_plan_fails_closed_when_the_wordpress_user_read_fails(): void {
		$GLOBALS['clm_test_get_users_error'] = 'Simulated user query failure';

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('WordPress users could not be read');
		Capabilities::role_policy_migration_plan('1.0.19', false);
	}

	public function test_upgrade_plan_fails_closed_when_authoritative_scope_reads_fail(): void {
		$db = $GLOBALS['wpdb'];
		self::assertInstanceOf(RoleProfilesWpdb::class, $db);
		$GLOBALS['clm_test_users'][690] = new WP_User(
			690,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array_fill_keys(Capabilities::overseer_defaults(), true)
		);
		$db->failGetColContaining = 'SELECT og.group_id';

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Authoritative user scopes could not be read');
		Capabilities::role_policy_migration_plan('1.0.19', false);
	}

	public function test_exact_current_profile_is_not_rewritten_or_logged_out(): void {
		$caps = array();
		$enabled = array_fill_keys(Capabilities::overseer_defaults(), true);
		foreach (Capabilities::all() as $capability) {
			$caps[$capability] = isset($enabled[$capability]);
		}
		$GLOBALS['clm_test_users'][701] = new WP_User(
			701,
			array('subscriber', Capabilities::ROLE_GROUP_OVERSEER),
			$caps
		);

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertCount(1, $plan);
		self::assertSame(Capabilities::ROLE_GROUP_OVERSEER, $plan[0]['role']);
		self::assertFalse($plan[0]['rewrite']);
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions']);
	}

	public function test_role_policy_migration_writes_an_audit_record_before_access_changes(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/src/Capabilities.php');
		$start = strpos($source, 'public static function apply_role_policy_migration');
		$end = strpos($source, 'private static function direct_canonical_capabilities', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$method = substr($source, $start, $end - $start);

		$auditStarted = strpos($method, "'access.role_policy_migration_started'");
		$revokeDevices = strpos($method, 'Mobile::revoke_user_devices');
		$persist = strpos($method, 'Access::persist_exact_user_access_state');
		$auditCompleted = strpos($method, "'access.role_policy_migrated'");
		self::assertIsInt($auditStarted);
		self::assertIsInt($revokeDevices);
		self::assertIsInt($persist);
		self::assertIsInt($auditCompleted);
		self::assertLessThan($revokeDevices, $auditStarted);
		self::assertLessThan($persist, $revokeDevices);
		self::assertLessThan($auditCompleted, $persist);
	}

	public function test_failed_completion_audit_is_retried_without_rewriting_the_exact_profile_again(): void {
		$db = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
				array('id' => 22, 'public_id' => 'group-b', 'label' => 'Group B', 'display_order' => 2),
			)
		);
		$db->failInsertAt = 2;
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_session_destructions'] = array();
		$GLOBALS['clm_test_users'][750] = new WP_User(
			750,
			array('subscriber', Capabilities::ROLE_GROUP_OVERSEER),
			array(
				'subscriber' => true,
				Capabilities::ROLE_GROUP_OVERSEER => true,
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
				Capabilities::MANAGE_MEETING_PROGRAM => true,
			)
		);

		$firstPlan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertCount(1, $firstPlan);
		self::assertTrue($firstPlan[0]['rewrite']);
		self::assertFalse(Capabilities::apply_role_policy_migration($firstPlan));
		self::assertSame(array('subscriber', Capabilities::ROLE_GROUP_OVERSEER), $GLOBALS['clm_test_users'][750]->roles);
		self::assertFalse(user_can($GLOBALS['clm_test_users'][750], Capabilities::MANAGE_GROUP_MEMBERS));
		self::assertFalse(user_can($GLOBALS['clm_test_users'][750], Capabilities::MANAGE_MEETING_PROGRAM));
		self::assertSame('', get_user_meta(750, 'clm_role_policy_version', true));
		self::assertCount(1, $GLOBALS['clm_test_session_destructions']);
		self::assertSame('access.role_policy_migration_started', $db->inserts[0]['data']['action_name']);
		self::assertSame('started', $db->inserts[0]['data']['outcome']);
		$startedMetadata = json_decode((string) $db->inserts[0]['data']['metadata'], true, 32, JSON_THROW_ON_ERROR);
		self::assertSame(Capabilities::ROLE_GROUP_OVERSEER, $startedMetadata['target_role']);
		self::assertSame(0, $startedMetadata['added_count']);
		self::assertSame(1, $startedMetadata['removed_count']);
		self::assertSame(4, $startedMetadata['source_capability_count']);

		$retryPlan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertCount(1, $retryPlan);
		self::assertFalse($retryPlan[0]['rewrite']);
		$db->failInsertAt = null;
		self::assertTrue(Capabilities::apply_role_policy_migration($retryPlan));
		self::assertSame('1.0.20', get_user_meta(750, 'clm_role_policy_version', true));
		self::assertCount(1, $GLOBALS['clm_test_session_destructions']);
		self::assertSame(array(), Capabilities::role_policy_migration_plan('1.0.19', false));
	}

	public function test_pending_administrator_deactivation_retry_preserves_recovery_and_completes(): void {
		$GLOBALS['wpdb'] = new RoleProfilesWpdb(array());
		$GLOBALS['clm_test_users'][760] = new WP_User(
			760,
			array('administrator'),
			array(
				'administrator' => true,
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_ACCESS => true,
			)
		);
		$GLOBALS['clm_test_user_meta'][760]['clm_role_policy_pending'] = 'none';
		$GLOBALS['clm_test_user_can_overrides'][760][Capabilities::MANAGE_ACCESS] = true;

		$plan = Capabilities::role_policy_migration_plan('1.0.19', false);
		self::assertCount(1, $plan);
		self::assertSame('', $plan[0]['role']);
		self::assertTrue($plan[0]['rewrite']);
		self::assertTrue(Capabilities::apply_role_policy_migration($plan));

		$user = $GLOBALS['clm_test_users'][760];
		self::assertSame(array('administrator'), $user->roles);
		self::assertArrayNotHasKey(Capabilities::MANAGE_ACCESS, $user->caps);
		self::assertTrue(user_can($user, Capabilities::MANAGE_ACCESS));
		self::assertFalse($user->caps[Capabilities::ACCESS_CONSOLE]);
		self::assertSame('1.0.20', get_user_meta(760, 'clm_role_policy_version', true));
		self::assertSame('', get_user_meta(760, 'clm_role_policy_pending', true));
		self::assertCount(1, $GLOBALS['clm_test_session_destructions']);
	}

	public function test_access_endpoint_enforces_one_server_derived_role_profile(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Oversight.php');
		$start = strpos($source, 'public static function update_access');
		$end = strpos($source, 'private static function compensate_access_failure', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$method = substr($source, $start, $end - $start);

		self::assertStringContainsString('1 !== count( $plugin_roles )', $method);
		self::assertStringContainsString("'exclusive_role_required'", $method);
		self::assertStringContainsString('Capabilities::role_defaults( $selected_role )', $method);
		self::assertStringContainsString('Capabilities::with_administrator_recovery( $preserved_roles, $role_capabilities )', $method);
		self::assertStringContainsString("'role_capability_mismatch'", $method);
		self::assertStringContainsString('Capabilities::role_requires_all_groups( $selected_role )', $method);
		self::assertStringNotContainsString("'territory_role_required'", $method);

		$derive = strpos($method, '$role_capabilities = null === $selected_role');
		$lastManager = strpos($method, "'last_access_manager'");
		self::assertIsInt($derive);
		self::assertIsInt($lastManager);
		self::assertLessThan($lastManager, $derive);
	}

	public function test_access_endpoint_rejects_noncanonical_role_profiles_before_any_mutation(): void {
		$db = new RoleProfilesWpdb(
			array(
				array('id' => 11, 'public_id' => 'group-a', 'label' => 'Group A', 'display_order' => 1),
				array('id' => 22, 'public_id' => 'group-b', 'label' => 'Group B', 'display_order' => 2),
			)
		);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 801;
		$GLOBALS['clm_test_session_token'] = 'role-policy-browser-session';
		$GLOBALS['clm_test_auth_cookie_user_id'] = 801;
		$GLOBALS['clm_test_ssl'] = true;
		unset($GLOBALS['clm_test_options']['clm_overseer_suite_bootstrap_access']);
		$GLOBALS['clm_test_session_destructions'] = array();
		$GLOBALS['clm_test_user_meta_updates'] = array();
		$GLOBALS['clm_test_user_meta_deletes'] = array();

		$actor = new WP_User(801, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$target = new WP_User(802, array('subscriber'), array('subscriber' => true));
		$GLOBALS['clm_test_users'] = array(801 => $actor, 802 => $target);
		$originalRoles = $target->roles;
		$originalCaps = $target->caps;

		$cases = array(
			'missing role contract' => array(
				'input' => array('groups' => array(11, 22)),
				'code' => 'role_contract_required',
				'status' => 409,
			),
			'multiple roles' => array(
				'input' => array(
					'groups' => array(11, 22),
					'roles' => array(Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_SECRETARY),
				),
				'code' => 'exclusive_role_required',
				'status' => 400,
			),
			'custom capability mix' => array(
				'input' => array(
					'groups' => array(11, 22),
					'roles' => array(Capabilities::ROLE_SECRETARY),
					'capabilities' => array(Capabilities::MANAGE_SUPPORT_ROSTER),
				),
				'code' => 'role_capability_mismatch',
				'status' => 409,
			),
			'partial congregation scope' => array(
				'input' => array(
					'groups' => array(11),
					'roles' => array(Capabilities::ROLE_SECRETARY),
				),
				'code' => 'all_groups_required',
				'status' => 400,
			),
		);

		foreach ($cases as $label => $case) {
			try {
				Oversight::update_access(802, $case['input']);
				self::fail('Expected role-policy rejection for ' . $label);
			} catch (Domain_Error $error) {
				self::assertSame($case['code'], $error->error_code(), $label);
				self::assertSame($case['status'], $error->status(), $label);
			}
		}

		self::assertSame($originalRoles, $target->roles);
		self::assertSame($originalCaps, $target->caps);
		self::assertSame(0, $db->mutationCount);
		self::assertSame(array(), $GLOBALS['clm_test_session_destructions']);
		self::assertSame(array(), $GLOBALS['clm_test_user_meta_updates']);
		self::assertSame(array(), $GLOBALS['clm_test_user_meta_deletes']);
	}
}
