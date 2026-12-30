<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Admin;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Security as Domain_Security;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Mobile;
use CLM\OverseerSuite\Rest\Controller;
use CLM\OverseerSuite\Rest\Oversight;
use CLM\OverseerSuite\Rest\Routes;
use CLM\OverseerSuite\Security_Hardening;
use CLM\OverseerSuite\Sensitive_Access;
use PHPUnit\Framework\TestCase;

final class AccessGroupsWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var list<int> */
	public array $groupIds = array();
	/** @var list<int>|null */
	public ?array $activeGroupIds = null;
	public bool $userGroupReadError = false;
	public bool $activeGroupReadError = false;
	public int $getColCalls = 0;
	/** @var list<string> */
	public array $queries = array();
	public ?Closure $onAccessLock = null;

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		++$this->getColCalls;
		if (str_contains($query, 'SELECT id FROM %i WHERE active = 1')) {
			if ($this->activeGroupReadError) {
				$this->last_error = 'active group read failed';
			}
			return $this->activeGroupIds ?? $this->groupIds;
		}
		if ($this->userGroupReadError) {
			$this->last_error = 'user scope read failed';
		}
		return $this->groupIds;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ('SELECT DATABASE()' === $query) {
			return 'access_test';
		}
		if (str_contains($query, 'GET_LOCK(')) {
			if ($this->onAccessLock instanceof Closure) {
				($this->onAccessLock)();
			}
			return '1';
		}
		if (str_contains($query, 'RELEASE_LOCK(')) {
			return '1';
		}
		return null;
	}
}

final class ActiveGroupWriteWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public bool $active = true;
	/** @var list<string> */
	public array $queries = array();

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = $args[$index++] ?? '';
				return '%i' === $match[0] ? '`' . (string) $value . '`' : (string) $value;
			},
			$query
		);
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		return array(7);
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ('SELECT DATABASE()' === $query) {
			return 'access_test';
		}
		if (str_contains($query, 'FOR UPDATE') && str_contains($query, 'active = 1')) {
			return $this->active ? '7' : null;
		}
		return null;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		return 0;
	}
}

final class BootstrapAccessWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var list<mixed> */
	public array $countResults = array('0', '0');
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<string,mixed>> */
	public array $inserts = array();

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ('SELECT DATABASE()' === $query) {
			return 'access_test';
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return '1';
		}
		if (str_contains($query, 'COUNT(*)')) {
			return array_shift($this->countResults);
		}
		return null;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		return 1;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int {
		unset($table, $formats);
		$this->inserts[] = $data;
		return 1;
	}
}

final class AccessSecurityTest extends TestCase {
	private mixed $originalWpdb;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_get_users_calls'] = array();
		$GLOBALS['clm_test_user_can_overrides'] = array();
		$GLOBALS['clm_test_filters'] = array();
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_environment_type'] = 'production';
		$GLOBALS['clm_test_home_url'] = 'https://example.test';
		$GLOBALS['clm_test_site_url'] = 'https://example.test';
		$GLOBALS['clm_test_session_token'] = '';
		$GLOBALS['clm_test_auth_cookie_user_id'] = null;
		$GLOBALS['clm_test_session_destructions'] = array();
		$GLOBALS['clm_test_transients'] = array();
		$GLOBALS['clm_test_options'] = array(
			Installer::SITE_UUID_OPTION => '123e4567-e89b-42d3-a456-426614174000',
		);
		$GLOBALS['clm_test_option_adds'] = array();
		$GLOBALS['clm_test_option_updates'] = array();
		$GLOBALS['clm_test_option_write_failure'] = false;
		$GLOBALS['clm_test_user_meta'] = array();
		$GLOBALS['clm_test_user_meta_updates'] = array();
		$GLOBALS['clm_test_user_meta_deletes'] = array();
		$GLOBALS['clm_test_user_meta_write_failure'] = false;
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_actions'] = array();
		$GLOBALS['clm_test_admin_menus'] = array();
		$GLOBALS['clm_test_admin_submenus'] = array();
		$GLOBALS['clm_test_removed_admin_submenus'] = array();
		$GLOBALS['clm_test_users_pages'] = array();
		unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_auth_cookie_user_id'] = null;
		$GLOBALS['clm_test_environment_type'] = 'production';
		$GLOBALS['clm_test_home_url'] = 'https://example.test';
		$GLOBALS['clm_test_site_url'] = 'https://example.test';
		unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
	}

	public function test_false_direct_manager_keys_do_not_satisfy_recovery_guard_across_pages(): void {
		for ($id = 1; $id <= 205; ++$id) {
			$GLOBALS['clm_test_users'][$id] = self::user(
				$id,
				array('subscriber'),
				array(Capabilities::MANAGE_ACCESS => 1 === $id)
			);
		}

		self::assertTrue(Access::is_only_effective_access_manager(1));
		self::assertCount(3, $GLOBALS['clm_test_get_users_calls']);
	}

	public function test_effective_manager_on_later_page_prevents_sole_manager_result(): void {
		for ($id = 1; $id <= 205; ++$id) {
			$GLOBALS['clm_test_users'][$id] = self::user(
				$id,
				array('subscriber'),
				array(Capabilities::MANAGE_ACCESS => in_array($id, array(1, 205), true))
			);
		}

		self::assertFalse(Access::is_only_effective_access_manager(1));
		self::assertCount(3, $GLOBALS['clm_test_get_users_calls']);
	}

	public function test_exact_access_state_is_re_read_and_rejects_effective_capability_divergence(): void {
		$user = self::user(7, array('subscriber'), array('subscriber' => true, 'clm_unknown_grant' => true));
		$GLOBALS['clm_test_users'][7] = $user;

		self::assertTrue(
			Access::persist_exact_user_access_state(
				7,
				array('subscriber'),
				true,
				array(Capabilities::ACCESS_CONSOLE, Capabilities::MANAGE_FIELD_SERVICE)
			)
		);
		self::assertSame(array('subscriber', Capabilities::ROLE_OVERSEER), $user->roles);
		self::assertArrayNotHasKey('clm_unknown_grant', $user->caps);
		self::assertTrue($user->caps[Capabilities::ACCESS_CONSOLE]);
		self::assertFalse($user->caps[Capabilities::MANAGE_ACCESS]);

		$GLOBALS['clm_test_user_can_overrides'][7][Capabilities::MANAGE_ACCESS] = true;
		self::assertFalse(
			Access::persist_exact_user_access_state(
				7,
				array('subscriber'),
				true,
				array(Capabilities::ACCESS_CONSOLE, Capabilities::MANAGE_FIELD_SERVICE)
			)
		);
	}

	public function test_exact_access_state_keeps_administrator_recovery_role_derived_and_removable(): void {
		$user = self::user(
			8,
			array('administrator'),
			array(
				'administrator' => true,
				Capabilities::MANAGE_ACCESS => false,
			)
		);
		$GLOBALS['clm_test_users'][8] = $user;
		// The lightweight WP_User test double does not expand role capabilities.
		$GLOBALS['clm_test_user_can_overrides'][8][Capabilities::MANAGE_ACCESS] = true;

		self::assertTrue(
			Access::persist_exact_user_access_state(
				8,
				array('administrator'),
				array(Capabilities::ROLE_SECRETARY),
				Capabilities::secretary_defaults()
			)
		);
		self::assertArrayNotHasKey(Capabilities::MANAGE_ACCESS, $user->caps);
		self::assertTrue(user_can($user, Capabilities::MANAGE_ACCESS));
		self::assertTrue($user->caps[Capabilities::MANAGE_MEETING_PROGRAM]);
		self::assertFalse($user->caps[Capabilities::MANAGE_SUPPORT_ROSTER]);

		self::assertTrue(
			Access::persist_exact_user_access_state(
				8,
				array('administrator'),
				array(),
				array()
			)
		);
		self::assertSame(array('administrator'), $user->roles);
		self::assertArrayNotHasKey(Capabilities::MANAGE_ACCESS, $user->caps);
		self::assertTrue(user_can($user, Capabilities::MANAGE_ACCESS));
		self::assertFalse($user->caps[Capabilities::ACCESS_CONSOLE]);

		$user->remove_role('administrator');
		$user->add_role('subscriber');
		unset($GLOBALS['clm_test_user_can_overrides'][8][Capabilities::MANAGE_ACCESS]);
		self::assertFalse(user_can($user, Capabilities::MANAGE_ACCESS));
		self::assertArrayNotHasKey(Capabilities::MANAGE_ACCESS, $user->caps);
	}

	public function test_application_passwords_are_disabled_for_access_managers(): void {
		$manager = self::user(11, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$ordinary = self::user(12, array('subscriber'), array('read' => true));
		$overseer = self::user(15, array(Capabilities::ROLE_OVERSEER), array(Capabilities::ACCESS_CONSOLE => true));

		self::assertFalse(Sensitive_Access::disable_application_passwords(true, $manager));
		self::assertFalse(Sensitive_Access::disable_application_passwords(true, $overseer));
		self::assertTrue(Sensitive_Access::disable_application_passwords(true, $ordinary));
	}

	public function test_secure_wordpress_session_and_capability_are_sufficient_for_rest_access(): void {
		$GLOBALS['clm_test_current_user_id'] = 13;
		$GLOBALS['clm_test_session_token'] = 'current-cookie-session';
		$GLOBALS['clm_test_users'][13] = self::user(
			13,
			array('administrator'),
			array(Capabilities::MANAGE_ACCESS => true)
		);

		$permission = Controller::permission(Capabilities::MANAGE_ACCESS);
		self::assertTrue($permission(new WP_REST_Request('POST', '/access')));
		self::assertTrue(Sensitive_Access::require_browser_session());
	}

	public function test_browser_session_policy_rejects_insecure_logged_out_and_non_cookie_requests(): void {
		$GLOBALS['clm_test_ssl'] = false;
		$result = Sensitive_Access::require_browser_session();
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_https_required', $result->get_error_code());

		$GLOBALS['clm_test_ssl'] = true;
		$result = Sensitive_Access::require_browser_session();
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_authentication_required', $result->get_error_code());

		$GLOBALS['clm_test_current_user_id'] = 14;
		$GLOBALS['clm_test_users'][14] = self::user(
			14,
			array('administrator'),
			array(Capabilities::MANAGE_ACCESS => true)
		);
		$result = Sensitive_Access::require_browser_session();
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_cookie_session_required', $result->get_error_code());

		$GLOBALS['clm_test_session_token'] = 'revoked-cookie-session';
		$GLOBALS['clm_test_invalid_session_tokens'][] = 'revoked-cookie-session';
		$result = Sensitive_Access::require_browser_session();
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_cookie_session_required', $result->get_error_code());

		$GLOBALS['clm_test_invalid_session_tokens'] = array();
		$GLOBALS['clm_test_session_token'] = 'current-session-without-cookie';
		$GLOBALS['clm_test_auth_cookie_user_id'] = 0;
		$result = Sensitive_Access::require_browser_session();
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_cookie_session_required', $result->get_error_code());

		$GLOBALS['clm_test_auth_cookie_user_id'] = 15;
		$GLOBALS['clm_test_users'][15] = self::user(15, array('subscriber'), array());
		$result = Sensitive_Access::require_browser_session();
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_cookie_session_required', $result->get_error_code());
	}

	public function test_root_group_write_lock_revalidates_active_state_inside_the_transaction(): void {
		$db = new ActiveGroupWriteWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 120;
		$GLOBALS['clm_test_users'][120] = self::user(
			120,
			array(Capabilities::ROLE_OVERSEER),
			array(Capabilities::MANAGE_GROUP_MEMBERS => true)
		);

		Db::transaction(static fn () => Domain_Security::lock_active_group_for_write(7, Capabilities::MANAGE_GROUP_MEMBERS));
		self::assertContains('COMMIT', $db->queries);
		self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'deleted_at IS NULL') && str_contains($query, 'FOR UPDATE')));
		$this->expectException(LogicException::class);
		Domain_Security::lock_active_group_for_write(7, Capabilities::MANAGE_GROUP_MEMBERS);
	}

	public function test_root_group_write_lock_rejects_a_group_deactivated_after_initial_authorization(): void {
		$db = new ActiveGroupWriteWpdb();
		$db->active = false;
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 121;
		$GLOBALS['clm_test_users'][121] = self::user(
			121,
			array(Capabilities::ROLE_OVERSEER),
			array(Capabilities::MANAGE_GROUP_MEMBERS => true)
		);

		try {
			Db::transaction(static fn () => Domain_Security::lock_active_group_for_write(7, Capabilities::MANAGE_GROUP_MEMBERS));
			self::fail('Expected a deactivated target group to reject the late write.');
		} catch (Domain_Error $error) {
			self::assertSame('group_inactive', $error->error_code());
		}
		self::assertContains('ROLLBACK', $db->queries);
	}

	public function test_sensitive_access_exposes_no_secondary_login_surface(): void {
		Sensitive_Access::register();
		$reflection = new ReflectionClass(Sensitive_Access::class);
		$source = file_get_contents($reflection->getFileName());
		self::assertIsString($source);

		self::assertArrayNotHasKey('rest_api_init', $GLOBALS['clm_test_actions']);
		self::assertArrayNotHasKey('admin_post_clm_sensitive_reauth_start', $GLOBALS['clm_test_actions']);
		self::assertArrayNotHasKey('admin_post_clm_sensitive_reauth_complete', $GLOBALS['clm_test_actions']);
		self::assertArrayHasKey('wp_is_application_passwords_available_for_user', $GLOBALS['clm_test_filters']);
		self::assertFalse(method_exists(Sensitive_Access::class, 'register_route'));
		self::assertFalse(method_exists(Sensitive_Access::class, 'unlock'));
		self::assertFalse(method_exists(Sensitive_Access::class, 'is_unlocked'));
		self::assertFalse(method_exists(Sensitive_Access::class, 'require_unlocked'));
		self::assertFalse(method_exists(Sensitive_Access::class, 'unlock_key'));
		self::assertFalse(method_exists(Sensitive_Access::class, 'failure_count'));
		self::assertFalse(method_exists(Sensitive_Access::class, 'reauth_contract'));
		self::assertFalse(method_exists(Sensitive_Access::class, 'start_reauthentication'));
		self::assertFalse(method_exists(Sensitive_Access::class, 'complete_reauthentication'));
		self::assertStringNotContainsString('/sensitive-unlock', $source);
		self::assertStringNotContainsString('wp_check_password(', $source);
		self::assertStringNotContainsString('clm_overseer_recent_mfa', $source);
		self::assertStringNotContainsString('get_transient(', $source);
		self::assertStringNotContainsString('set_transient(', $source);
	}

	public function test_pending_first_run_bootstrap_allows_only_the_exact_user_and_session(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array_fill(0, 10, '0');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 81;
		$GLOBALS['clm_test_users'][81] = self::user(81, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session-a';
		$state = array(
			'user_id' => 81,
			'status' => 'pending',
			'session' => self::bootstrap_session_digest(81),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $state;

		self::assertTrue(Sensitive_Access::is_first_run_bootstrap_session(81));
		self::assertTrue(Sensitive_Access::require_browser_session());
		self::assertSame($state, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);

		$GLOBALS['clm_test_session_token'] = 'bootstrap-session-b';
		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(81));
		$result = Sensitive_Access::require_browser_session();
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_bootstrap_session_required', $result->get_error_code());
		self::assertSame($state, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);

		$GLOBALS['clm_test_session_token'] = 'bootstrap-session-a';
		self::assertTrue(Sensitive_Access::is_first_run_bootstrap_session(81));
	}

	public function test_pending_first_run_bootstrap_rejects_a_different_cookie_session(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array_fill(0, 4, '0');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 82;
		$GLOBALS['clm_test_users'][82] = self::user(82, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_session_token'] = 'activation-session';
		$pending = array(
			'user_id' => 82,
			'status' => 'pending',
			'session' => self::bootstrap_session_digest(82),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $pending;
		$GLOBALS['clm_test_session_token'] = 'different-session';

		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(82));
		$result = Sensitive_Access::require_browser_session();
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_bootstrap_session_required', $result->get_error_code());
		self::assertSame($pending, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
		self::assertFalse((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'wp_clm_groups')));
	}

	public function test_pending_first_run_bootstrap_cannot_be_claimed_by_a_different_user(): void {
		$db = new BootstrapAccessWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 83;
		$GLOBALS['clm_test_users'][83] = self::user(83, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$pending = array(
			'user_id' => 81,
			'status' => 'pending',
			'session' => self::bootstrap_session_digest(81),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $pending;

		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(81));
		self::assertTrue(Sensitive_Access::require_browser_session());
		self::assertSame($pending, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
	}

	public function test_malformed_expired_and_consumed_states_do_not_authorize_a_bootstrap_session(): void {
		$db = new BootstrapAccessWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 84;
		$GLOBALS['clm_test_users'][84] = self::user(84, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$digest = self::bootstrap_session_digest(84);
		$now = time();
		$states = array(
			array('state' => array('user_id' => 84, 'status' => 'awaiting_actor'), 'error' => null),
			array('state' => array('user_id' => 84, 'status' => 'consumed'), 'error' => null),
			array('state' => array('user_id' => 84, 'status' => 'pending'), 'error' => 'clm_bootstrap_state_unavailable'),
			array('state' => array('user_id' => 84, 'status' => 'pending', 'session' => $digest, 'expires_at' => $now + HOUR_IN_SECONDS, 'unexpected' => true), 'error' => 'clm_bootstrap_state_unavailable'),
			array('state' => array('user_id' => 84, 'status' => 'in_progress', 'session' => str_repeat('0', 64), 'expires_at' => $now + HOUR_IN_SECONDS), 'error' => 'clm_bootstrap_session_required'),
			array('state' => array('user_id' => 84, 'status' => 'in_progress', 'session' => $digest, 'expires_at' => $now - 1), 'error' => null),
			array('state' => array('user_id' => 84, 'status' => 'in_progress', 'session' => $digest, 'expires_at' => $now + HOUR_IN_SECONDS + MINUTE_IN_SECONDS), 'error' => 'clm_bootstrap_state_unavailable'),
			array('state' => array('user_id' => 84, 'status' => 'in_progress', 'session' => $digest, 'expires_at' => (string) ($now + HOUR_IN_SECONDS)), 'error' => 'clm_bootstrap_state_unavailable'),
		);

		foreach ($states as $case) {
			$state = $case['state'];
			$db->countResults = array('0', '0');
			$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $state;
			self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(84));
			$result = Sensitive_Access::require_browser_session();
			if (null !== $case['error']) {
				self::assertInstanceOf(WP_Error::class, $result);
				self::assertSame($case['error'], $result->get_error_code());
			} else {
				self::assertTrue($result);
			}
			self::assertSame($state, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
		}
	}

	public function test_configured_cli_marker_cannot_lock_out_its_named_operator(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array('1');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 85;
		$GLOBALS['clm_test_users'][85] = self::user(
			85,
			array('administrator'),
			array(
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::MANAGE_SECURITY => true,
			)
		);
		$GLOBALS['clm_test_session_token'] = 'post-import-browser-session';
		$marker = array('user_id' => 85, 'status' => 'awaiting_actor');
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $marker;

		Sensitive_Access::maybe_bind_legacy_bootstrap();

		self::assertSame($marker, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(85));
		self::assertTrue(Sensitive_Access::require_browser_session());
	}

	public function test_unverifiable_bootstrap_scope_history_fails_closed(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array('invalid');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 841;
		$GLOBALS['clm_test_users'][841] = self::user(841, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = array(
			'user_id' => 841,
			'status' => 'pending',
			'session' => self::bootstrap_session_digest(841),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);

		$result = Sensitive_Access::require_browser_session();

		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_bootstrap_state_unavailable', $result->get_error_code());
		self::assertSame(503, $result->get_error_data()['status']);
	}

	public function test_first_run_session_probe_fails_closed_when_scope_history_is_present_or_unverifiable(): void {
		$GLOBALS['clm_test_current_user_id'] = 85;
		$GLOBALS['clm_test_users'][85] = self::user(85, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$pending = array(
			'user_id' => 85,
			'status' => 'pending',
			'session' => self::bootstrap_session_digest(85),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);

		foreach (array(array('1'), array(null), array('invalid')) as $counts) {
			$db = new BootstrapAccessWpdb();
			$db->countResults = $counts;
			$GLOBALS['wpdb'] = $db;
			$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $pending;
			self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(85));
			self::assertSame($pending, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
		}
	}

	public function test_in_progress_bootstrap_continues_after_multiple_groups_while_no_active_scope_exists(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array_fill(0, 4, '0');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 86;
		$GLOBALS['clm_test_users'][86] = self::user(86, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = array(
			'user_id' => 86,
			'status' => 'in_progress',
			'session' => self::bootstrap_session_digest(86),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);

		self::assertTrue(Sensitive_Access::is_first_run_bootstrap_session(86));
		self::assertTrue(Sensitive_Access::require_browser_session());
		self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'WHERE user_id = %d')));
		self::assertFalse((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'wp_clm_groups')));
	}

	public function test_scope_history_ends_first_run_session_pinning(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array('1', '1');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 87;
		$GLOBALS['clm_test_users'][87] = self::user(87, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$state = array(
			'user_id' => 87,
			'status' => 'in_progress',
			'session' => self::bootstrap_session_digest(87),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = $state;

		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(87));
		self::assertTrue(Sensitive_Access::require_browser_session());
		self::assertSame($state, $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]);
	}

	public function test_first_run_session_probe_requires_the_exact_session_and_no_scope_history(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array('0');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 88;
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$GLOBALS['clm_test_users'][88] = self::user(88, array('administrator'), array(Capabilities::MANAGE_ACCESS => true));
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = array(
			'user_id' => 88,
			'status' => 'pending',
			'session' => self::bootstrap_session_digest(88),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);

		self::assertTrue(Sensitive_Access::is_first_run_bootstrap_session(88));
		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(89));

		$GLOBALS['clm_test_session_token'] = 'different-session';
		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(88));

		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$db->countResults = array('1');
		self::assertFalse(Sensitive_Access::is_first_run_bootstrap_session(88));
	}

	public function test_first_run_bootstrap_consumption_is_one_time_and_requires_a_bound_state(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array('1');
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 88;
		$GLOBALS['clm_test_session_token'] = 'bootstrap-session';
		$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION] = array(
			'user_id' => 88,
			'status' => 'pending',
			'session' => self::bootstrap_session_digest(88),
			'expires_at' => time() + HOUR_IN_SECONDS,
		);

		self::assertFalse(Sensitive_Access::consume_first_run_bootstrap(89));
		self::assertSame('pending', $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]['status']);
		self::assertSame(array(), $GLOBALS['clm_test_option_updates']);

		$db->countResults = array('0', '1');
		self::assertFalse(Sensitive_Access::consume_first_run_bootstrap(88));
		self::assertSame('pending', $GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]['status']);
		self::assertSame(array(), $GLOBALS['clm_test_option_updates']);

		self::assertTrue(Sensitive_Access::consume_first_run_bootstrap(88));
		self::assertSame(
			array('user_id' => 88, 'status' => 'consumed'),
			$GLOBALS['clm_test_options'][Installer::BOOTSTRAP_ACCESS_OPTION]
		);
		self::assertCount(1, $GLOBALS['clm_test_option_updates']);

		self::assertTrue(Sensitive_Access::consume_first_run_bootstrap(88));
		self::assertCount(1, $GLOBALS['clm_test_option_updates']);
	}

	public function test_failed_bootstrap_scope_cleanup_deletes_only_revoked_history(): void {
		$db = new BootstrapAccessWpdb();
		$db->countResults = array('0', '0');
		$GLOBALS['wpdb'] = $db;

		self::assertTrue(Access::clear_failed_bootstrap_scope_history(90));
		self::assertTrue((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'DELETE FROM')));
		self::assertContains('COMMIT', $db->queries);

		$db = new BootstrapAccessWpdb();
		$db->countResults = array('1');
		$GLOBALS['wpdb'] = $db;
		self::assertFalse(Access::clear_failed_bootstrap_scope_history(90));
		self::assertFalse((bool) array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'DELETE FROM')));
		self::assertContains('ROLLBACK', $db->queries);
	}

	public function test_session_revocation_preserves_only_the_exact_bootstrap_cookie(): void {
		$revoke = new ReflectionMethod(Oversight::class, 'revoke_access_sessions');
		$GLOBALS['clm_test_current_user_id'] = 91;
		$GLOBALS['clm_test_session_token'] = 'bootstrap-cookie-token';

		$revoke->invoke(null, 91, true);
		$revoke->invoke(null, 91, false);
		$revoke->invoke(null, 92, true);

		self::assertSame(
			array(
				array('user_id' => 91, 'method' => 'destroy_others', 'token' => 'bootstrap-cookie-token'),
				array('user_id' => 91, 'method' => 'destroy_all'),
				array('user_id' => 92, 'method' => 'destroy_all'),
			),
			$GLOBALS['clm_test_session_destructions']
		);
	}

	public function test_every_group_scope_revocation_closes_mobile_and_browser_credentials(): void {
		foreach (array('update', 'delete', 'revoke_overseer') as $method) {
			$source = self::method_source(Groups::class, $method);
			$mobile = strpos($source, 'Mobile::revoke_user_devices( $user_id )');
			$browser = strpos($source, 'WP_Session_Tokens::get_instance( $user_id )->destroy_all()');

			self::assertIsInt($mobile, $method . ' must revoke mobile access.');
			self::assertIsInt($browser, $method . ' must revoke WordPress sessions.');
			self::assertLessThan($browser, $mobile, $method . ' must attempt mobile revocation before returning.');
		}
	}

	public function test_bootstrap_is_consumed_only_after_a_successful_nonempty_scope_assignment(): void {
		$assign = self::method_source(Groups::class, 'assign_overseer');
		$create = self::method_source(Groups::class, 'create');
		$delete = self::method_source(Groups::class, 'delete');
		$updateAccess = self::method_source(Oversight::class, 'update_access');

		self::assertMatchesRegularExpression('/\n\t\t\);\n\t\t\\\\CLM\\\\OverseerSuite\\\\Sensitive_Access::consume_first_run_bootstrap\( \$user_id \);/', $assign);
		self::assertStringNotContainsString('consume_first_run_bootstrap', $create);
		self::assertStringNotContainsString('consume_first_run_bootstrap', $delete);
		self::assertStringContainsString('Sensitive_Access::consume_first_run_bootstrap( $user_id );', $updateAccess);
		$finalAudit = strpos($updateAccess, "'access.capabilities_updated'");
		$finalAuditCompensation = strpos($updateAccess, "'final_audit'");
		$nonemptyGuard = strpos($updateAccess, 'if ( array() !== $groups )');
		$consume = strpos($updateAccess, 'consume_first_run_bootstrap');
		$return = strrpos($updateAccess, 'return array(');
		self::assertIsInt($finalAudit);
		self::assertIsInt($finalAuditCompensation);
		self::assertIsInt($nonemptyGuard);
		self::assertIsInt($consume);
		self::assertIsInt($return);
		self::assertLessThan($finalAuditCompensation, $finalAudit);
		self::assertLessThan($nonemptyGuard, $finalAuditCompensation);
		self::assertLessThan($consume, $nonemptyGuard);
		self::assertLessThan($return, $consume);
		self::assertStringNotContainsString("if ( array() !== \$result['groups'] )", $updateAccess);
	}

	public function test_bootstrap_self_finalization_preserves_then_closes_the_setup_session_and_compensates_for_retry(): void {
		$updateAccess = self::method_source(Oversight::class, 'update_access');
		$compensate = self::method_source(Oversight::class, 'compensate_access_failure');
		$provisioningLock = strpos($updateAccess, 'return Access::with_provisioning_lock(');
		$probe = strpos($updateAccess, 'Sensitive_Access::is_first_run_bootstrap_session( $user_id )');
		$preserve = strpos($updateAccess, '$preserve_bootstrap_session = $bootstrap_self_finalize && array() !== $groups');
		$stagedRevoke = strpos($updateAccess, 'self::revoke_access_sessions( $user_id, $preserve_bootstrap_session )');
		$finalAuditCompensation = strpos($updateAccess, "self::compensate_access_failure( \$user_id, \$preserved_roles, \$retain_recovery_on_failure, \$preserve_bootstrap_session, 'final_audit' )");
		$consume = strpos($updateAccess, 'Sensitive_Access::consume_first_run_bootstrap( $user_id )');
		$closeAll = strpos($updateAccess, '\\WP_Session_Tokens::get_instance( $user_id )->destroy_all()');
		self::assertIsInt($provisioningLock);
		self::assertIsInt($probe);
		self::assertIsInt($preserve);
		self::assertIsInt($stagedRevoke);
		self::assertIsInt($finalAuditCompensation);
		self::assertIsInt($consume);
		self::assertIsInt($closeAll);
		self::assertLessThan($probe, $provisioningLock);
		self::assertLessThan($preserve, $probe);
		self::assertLessThan($stagedRevoke, $preserve);
		self::assertLessThan($finalAuditCompensation, $stagedRevoke);
		self::assertLessThan($closeAll, $finalAuditCompensation);
		self::assertLessThan($consume, $closeAll);

		self::assertStringContainsString('self::revoke_access_sessions( $user_id, $preserve_bootstrap )', $compensate);
		self::assertStringContainsString('Access::revoke_user_groups_fail_closed( $user_id )', $compensate);
		self::assertStringContainsString('Access::clear_failed_bootstrap_scope_history( $user_id )', $compensate);
		self::assertStringContainsString('self::revoke_access_sessions( $user_id, $preserve_bootstrap && $history_cleared && $state_verified )', $compensate);
	}

	public function test_authoritative_group_read_skips_an_identical_usermeta_mirror(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(2, 7);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_user_meta'][42][Access::USER_META_GROUPS] = array(2, 7);

		self::assertSame(array(2, 7), Access::refresh_user_groups(42));
		self::assertSame(array(), $GLOBALS['clm_test_user_meta_updates']);
	}

	public function test_authoritative_group_read_repairs_a_stale_usermeta_mirror_once(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(2, 7);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_user_meta'][43][Access::USER_META_GROUPS] = array(2);

		self::assertSame(array(2, 7), Access::refresh_user_groups(43));
		self::assertCount(1, $GLOBALS['clm_test_user_meta_updates']);
		self::assertSame(array(2, 7), $GLOBALS['clm_test_user_meta'][43][Access::USER_META_GROUPS]);
		self::assertSame(array(2, 7), Access::user_groups(43));
		self::assertCount(1, $GLOBALS['clm_test_user_meta_updates']);
	}

	public function test_verified_group_refresh_does_not_publish_empty_state_after_a_read_failure(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(9);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_user_meta'][44][Access::USER_META_GROUPS] = array(9);
		Access::refresh_user_group_cache(44);

		$db->groupIds = array();
		$db->userGroupReadError = true;
		try {
			Access::refresh_user_groups_verified(44);
			self::fail('A failed authoritative scope read was accepted as an empty scope set.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Authoritative user scopes could not be read', $error->getMessage());
		}

		self::assertSame(array(9), $GLOBALS['clm_test_user_meta'][44][Access::USER_META_GROUPS]);
		self::assertSame(array(9), Access::user_groups(44));
		self::assertSame(array(), $GLOBALS['clm_test_user_meta_updates']);
	}

	public function test_verified_group_refresh_publishes_mirror_only_after_a_successful_read(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(2, 7);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_user_meta'][45][Access::USER_META_GROUPS] = array(2);

		self::assertSame(array(2, 7), Access::refresh_user_groups_verified(45));
		self::assertSame(array(2, 7), $GLOBALS['clm_test_user_meta'][45][Access::USER_META_GROUPS]);
		self::assertSame(array(2, 7), Access::user_groups(45));
		self::assertCount(1, $GLOBALS['clm_test_user_meta_updates']);
	}

	public function test_unscoped_access_manager_is_routed_to_setup_without_relaxing_rest_access(): void {
		$db = new AccessGroupsWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 61;
		$GLOBALS['clm_test_users'][61] = self::user(
			61,
			array('administrator'),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
			)
		);
		Access::refresh_user_groups(61);

		$effectiveModule = new ReflectionMethod(Admin::class, 'effective_module');
		self::assertSame('access', $effectiveModule->invoke(null, 'groups'));

		$permission = Access::permission(Capabilities::ACCESS_CONSOLE);
		self::assertInstanceOf(WP_Error::class, $permission);
		self::assertSame('clm_group_scope_required', $permission->get_error_code());
		self::assertTrue(Access::permission(Capabilities::MANAGE_ACCESS));

		Admin::register_menus();
		self::assertSame(Capabilities::MANAGE_ACCESS, $GLOBALS['clm_test_admin_menus'][0]['capability']);
		self::assertContains('clm-overseer-people', array_column($GLOBALS['clm_test_removed_admin_submenus'], 'submenu_slug'));
		self::assertContains('clm-overseer-access', array_column($GLOBALS['clm_test_admin_submenus'], 'menu_slug'));
	}

	public function test_explicit_nonsequential_group_scope_restores_the_requested_module(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(42);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 62;
		$GLOBALS['clm_test_users'][62] = self::user(
			62,
			array('administrator'),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
			)
		);
		Access::refresh_user_groups(62);

		$effectiveModule = new ReflectionMethod(Admin::class, 'effective_module');
		self::assertSame('groups', $effectiveModule->invoke(null, 'groups'));
		self::assertTrue(Access::permission(Capabilities::ACCESS_CONSOLE));

		Admin::register_menus();
		self::assertSame(Capabilities::ACCESS_CONSOLE, $GLOBALS['clm_test_admin_menus'][0]['capability']);
		self::assertSame(array(), $GLOBALS['clm_test_removed_admin_submenus']);
	}

	public function test_unrelated_wordpress_user_does_not_trigger_scope_reads_or_plugin_menus(): void {
		$db = new AccessGroupsWpdb();
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 63;
		$GLOBALS['clm_test_users'][63] = self::user(63, array('subscriber'), array('read' => true));

		Admin::register_menus();

		self::assertSame(0, $db->getColCalls);
		self::assertSame(array(), $GLOBALS['clm_test_admin_menus']);
		self::assertSame(array(), $GLOBALS['clm_test_admin_submenus']);
	}

	public function test_partially_scoped_manager_does_not_see_congregation_wide_modules(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(42);
		$db->activeGroupIds = array(42, 77);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 64;
		$GLOBALS['clm_test_users'][64] = self::user(
			64,
			array('administrator'),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
				Capabilities::MANAGE_MEETING_PROGRAM => true,
			)
		);
		Access::refresh_user_groups(64);

		Admin::register_menus();
		$slugs = array_column($GLOBALS['clm_test_admin_submenus'], 'menu_slug');

		self::assertContains('clm-overseer-people', $slugs);
		self::assertNotContains('clm-overseer-meetings', $slugs);
		self::assertSame('clm_congregation_scope_required', Access::permission(Capabilities::MANAGE_MEETING_PROGRAM)->get_error_code());
	}

	public function test_fresh_service_permission_rechecks_capability_and_every_active_group(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(42);
		$db->activeGroupIds = array(42, 77);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 65;
		$user = self::user(
			65,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array(Capabilities::MANAGE_SERVICE_SCHEDULE => true)
		);
		$GLOBALS['clm_test_users'][65] = $user;

		$partial = Access::refresh_current_user_permission(Capabilities::MANAGE_SERVICE_SCHEDULE);
		self::assertInstanceOf(WP_Error::class, $partial);
		self::assertSame('clm_congregation_scope_required', $partial->get_error_code());

		$db->groupIds = array(42, 77);
		self::assertTrue(Access::refresh_current_user_permission(Capabilities::MANAGE_SERVICE_SCHEDULE));

		$user->caps[Capabilities::MANAGE_SERVICE_SCHEDULE] = false;
		$user->allcaps[Capabilities::MANAGE_SERVICE_SCHEDULE] = false;
		$revoked = Access::refresh_current_user_permission(Capabilities::MANAGE_SERVICE_SCHEDULE);
		self::assertInstanceOf(WP_Error::class, $revoked);
		self::assertSame('clm_forbidden', $revoked->get_error_code());
		try {
			Domain_Security::require_fresh_cap(Capabilities::MANAGE_SERVICE_SCHEDULE);
			self::fail('Expected freshly revoked service access to be denied.');
		} catch (Domain_Error $error) {
			self::assertSame('forbidden', $error->error_code());
			self::assertSame(403, $error->status());
		}
	}

	public function test_congregation_resource_guard_denies_partial_scope_and_allows_every_active_group(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(42);
		$db->activeGroupIds = array(42, 77);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 168;
		$GLOBALS['clm_test_users'][168] = self::user(
			168,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array(Capabilities::MANAGE_TERRITORIES => true)
		);

		try {
			Domain_Security::require_all_active_groups(Capabilities::MANAGE_TERRITORIES);
			self::fail('Expected a partially scoped territory manager to be denied the global boundary.');
		} catch (Domain_Error $error) {
			self::assertSame(403, $error->status());
			self::assertSame('congregation_scope_required', $error->error_code());
		}

		$db->groupIds = array(42, 77);
		Domain_Security::require_all_active_groups(Capabilities::MANAGE_TERRITORIES);
		$this->addToAssertionCount(1);
	}

	public function test_nullable_scope_helpers_distinguish_group_and_congregation_resources(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(42);
		$db->activeGroupIds = array(42, 77);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 171;
		$GLOBALS['clm_test_users'][171] = self::user(
			171,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array(Capabilities::MANAGE_TERRITORIES => true)
		);

		self::assertFalse(Domain_Security::can_all_active_groups(Capabilities::MANAGE_TERRITORIES));
		self::assertFalse(Domain_Security::can_scope(null, Capabilities::MANAGE_TERRITORIES));
		self::assertTrue(Domain_Security::can_scope(42, Capabilities::MANAGE_TERRITORIES));

		try {
			Domain_Security::require_scope(null, Capabilities::MANAGE_TERRITORIES);
			self::fail('Expected a partially scoped manager to be denied an unassigned territory.');
		} catch (Domain_Error $error) {
			self::assertSame('congregation_scope_required', $error->error_code());
		}

		$db->groupIds = array(42, 77);
		self::assertTrue(Domain_Security::can_all_active_groups(Capabilities::MANAGE_TERRITORIES));
		self::assertTrue(Domain_Security::can_scope(null, Capabilities::MANAGE_TERRITORIES));
		Domain_Security::require_scope(null, Capabilities::MANAGE_TERRITORIES);
		$this->addToAssertionCount(1);
	}

	public function test_congregation_resource_guard_fails_closed_when_user_scope_query_fails(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(42);
		$db->activeGroupIds = array(42);
		$db->userGroupReadError = true;
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 169;
		$GLOBALS['clm_test_users'][169] = self::user(
			169,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array(Capabilities::MANAGE_TERRITORIES => true)
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Authoritative user scopes could not be read');
		Domain_Security::require_all_active_groups(Capabilities::MANAGE_TERRITORIES);
	}

	public function test_congregation_resource_guard_fails_closed_when_active_group_query_fails(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(42);
		$db->activeGroupIds = array(42);
		$db->activeGroupReadError = true;
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 170;
		$GLOBALS['clm_test_users'][170] = self::user(
			170,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array(Capabilities::MANAGE_TERRITORIES => true)
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Active groups could not be read');
		Domain_Security::require_all_active_groups(Capabilities::MANAGE_TERRITORIES);
	}

	public function test_authenticated_mutation_rechecks_access_after_waiting_for_the_mutex(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(7);
		$db->activeGroupIds = array(7);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 166;
		$user = self::user(
			166,
			array(Capabilities::ROLE_OVERSEER),
			array(Capabilities::MANAGE_GROUP_MEMBERS => true)
		);
		$GLOBALS['clm_test_users'][166] = $user;

		self::assertTrue(Access::permission(Capabilities::MANAGE_GROUP_MEMBERS));
		$db->onAccessLock = static function () use ($user): void {
			$user->caps[Capabilities::MANAGE_GROUP_MEMBERS] = false;
			$user->allcaps[Capabilities::MANAGE_GROUP_MEMBERS] = false;
		};
		$called = false;
		$wrapped = Controller::fresh_mutation(
			Capabilities::MANAGE_GROUP_MEMBERS,
			static function (WP_REST_Request $request) use (&$called): string {
				unset($request);
				$called = true;
				return 'mutated';
			}
		);

		$result = $wrapped(new WP_REST_Request('POST', '/participants'));

		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame('clm_forbidden', $result->get_error_code());
		self::assertFalse($called);
		self::assertCount(1, array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'GET_LOCK(')));
		self::assertCount(1, array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'RELEASE_LOCK(')));
		$refresh = self::method_source(Access::class, 'refresh_current_user_permission');
		$install = strpos($refresh, "\$GLOBALS['current_user'] = \$user;");
		$scope_refresh = strpos($refresh, 'self::refresh_user_groups( $user_id )');
		self::assertIsInt($install);
		self::assertIsInt($scope_refresh);
		self::assertLessThan($scope_refresh, $install);
	}

	public function test_authenticated_mutation_runs_once_when_fresh_access_remains_valid(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(8);
		$db->activeGroupIds = array(8);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 167;
		$GLOBALS['clm_test_users'][167] = self::user(
			167,
			array(Capabilities::ROLE_OVERSEER),
			array(Capabilities::MANAGE_GROUP_MEMBERS => true)
		);
		$calls = 0;
		$wrapped = Controller::fresh_mutation(
			Capabilities::MANAGE_GROUP_MEMBERS,
			static function (WP_REST_Request $request) use (&$calls): string {
				unset($request);
				++$calls;
				return 'mutated';
			}
		);

		self::assertSame('mutated', $wrapped(new WP_REST_Request('POST', '/participants')));
		self::assertSame(1, $calls);
		self::assertCount(1, array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'GET_LOCK(')));
		self::assertCount(1, array_filter($db->queries, static fn (string $query): bool => str_contains($query, 'RELEASE_LOCK(')));
	}

	public function test_route_mutation_detection_handles_combined_methods_and_explicit_read_posts(): void {
		$method = new ReflectionMethod(Routes::class, 'is_mutation_method');
		self::assertFalse($method->invoke(null, 'GET'));
		self::assertFalse($method->invoke(null, array('GET', 'HEAD')));
		self::assertTrue($method->invoke(null, 'PUT, PATCH'));
		self::assertTrue($method->invoke(null, array('GET', 'POST')));

		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString(
			"self::route( '/schedule/import', 'POST', 'clm_manage_meeting_program', static fn( \\WP_REST_Request \$r ) => Controller::run( static fn(): array => Schedule_Importer::handle( \$r ) ), array(), false );",
			$routes
		);
		self::assertStringContainsString(
			"self::route( '/support/digests/preview', 'POST', 'clm_manage_support_roster', static fn( \\WP_REST_Request \$r ) => Controller::run( static fn() => Support_Digests::preview( Controller::body( \$r, array( 'weekId', 'sections' ), 4096 ) ) ), array(), false );",
			$routes
		);
	}

	public function test_mobile_admin_mutations_and_public_talk_swap_use_fresh_access(): void {
		$db = new AccessGroupsWpdb();
		$db->groupIds = array(9);
		$db->activeGroupIds = array(9);
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = 168;
		$user = self::user(
			168,
			array(Capabilities::ROLE_OVERSEER),
			array(Capabilities::MANAGE_PUBLIC_TALKS => true)
		);
		$GLOBALS['clm_test_users'][168] = $user;
		$db->onAccessLock = static function () use ($user): void {
			$user->caps[Capabilities::MANAGE_PUBLIC_TALKS] = false;
			$user->allcaps[Capabilities::MANAGE_PUBLIC_TALKS] = false;
		};
		$called = false;

		$result = Mobile::with_fresh_admin_access(
			static function () use (&$called): string {
				$called = true;
				return 'mutated';
			}
		);

		self::assertInstanceOf(WP_Error::class, $result);
		self::assertFalse($called);
		$swap = self::method_source(Mobile::class, 'swap_public_talk');
		$mutex = strpos($swap, 'Access::with_provisioning_lock(');
		$fresh = strpos($swap, 'Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS )');
		$write = strpos($swap, 'self::swap_public_talk_locked(');
		self::assertIsInt($mutex);
		self::assertIsInt($fresh);
		self::assertIsInt($write);
		self::assertLessThan($fresh, $mutex);
		self::assertLessThan($write, $fresh);

		// Changing a talk's details takes the same lock and fresh capability first.
		$details = self::method_source(Mobile::class, 'update_public_talk_details');
		$mutex = strpos($details, 'Access::with_provisioning_lock(');
		$fresh = strpos($details, 'Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS )');
		$write = strpos($details, 'self::update_public_talk_details_locked(');
		self::assertIsInt($mutex);
		self::assertIsInt($fresh);
		self::assertIsInt($write);
		self::assertLessThan($fresh, $mutex);
		self::assertLessThan($write, $fresh);
	}

	/** The one source resolver behind the mobile and public-form rate limits. */
	public function test_rate_limit_source_never_takes_an_unproven_forwarded_address(): void {
		$original = $_SERVER;
		try {
			$_SERVER['REMOTE_ADDR']          = '198.51.100.20';
			$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
			self::assertSame('198.51.100.20', Security_Hardening::abuse_control_source(), 'An untrusted peer cannot choose its bucket.');

			$_SERVER['REMOTE_ADDR']          = '192.0.2.10';
			$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.200, 203.0.113.9';
			self::assertSame('203.0.113.9', Security_Hardening::abuse_control_source(), 'Only the hop the trusted proxy added counts.');

			foreach (array(
				'a malformed hop'    => '203.0.113.9, nonsense',
				'more than 20 hops'  => implode(', ', array_fill(0, 21, '203.0.113.9')),
				'over 1024 bytes'    => str_repeat(' ', 1024) . '203.0.113.9',
			) as $case => $forwarded) {
				$_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
				self::assertSame('192.0.2.10', Security_Hardening::abuse_control_source(), $case);
			}

			$_SERVER['HTTP_X_FORWARDED_FOR'] = implode(', ', array_fill(0, 20, '203.0.113.9'));
			self::assertSame('203.0.113.9', Security_Hardening::abuse_control_source(), '20 hops are still read.');

			unset($_SERVER['REMOTE_ADDR']);
			self::assertSame('unknown', Security_Hardening::abuse_control_source());
		} finally {
			$_SERVER = $original;
		}
	}

	public function test_forwarded_https_is_accepted_only_from_an_explicit_trusted_proxy(): void {
		$GLOBALS['clm_test_ssl'] = false;
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
		self::assertTrue(Security_Hardening::request_is_https());

		// HTTPS trust compares the peer address as written, unlike the rate-limit source.
		$_SERVER['REMOTE_ADDR'] = '::ffff:192.0.2.10';
		self::assertFalse(Security_Hardening::request_is_https(), 'A mapped form of a trusted proxy is not the configured address.');

		$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
		self::assertFalse(Security_Hardening::request_is_https());

		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https,http';
		self::assertFalse(Security_Hardening::request_is_https());
	}

	public function test_verified_user_groups_for_users_batches_validates_and_fails_closed(): void {
		$db = new class() {
			public string $prefix = 'wp_';
			public string $last_error = '';
			/** @var list<array<string,mixed>>|null */
			public ?array $rows = array();
			public string $errorOnQuery = '';
			public int $calls = 0;

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			/** @return list<array<string,mixed>>|null */
			public function get_results(string $query, mixed $output = null): ?array {
				unset($query, $output);
				++$this->calls;
				if ('' !== $this->errorOnQuery) {
					$this->last_error = $this->errorOnQuery;
				}
				return $this->rows;
			}
		};
		$GLOBALS['wpdb'] = $db;

		// Empty input executes zero queries.
		self::assertSame(array(), Access::verified_user_groups_for_users(array()));
		self::assertSame(0, $db->calls);

		// Batches multiple users, deduplicates, sorts numerically, and initializes users with no groups.
		$db->rows = array(
			array('user_id' => '20', 'group_id' => '9'),
			array('user_id' => 10, 'group_id' => 5),
			array('user_id' => '10', 'group_id' => '2'),
			array('user_id' => 10, 'group_id' => 5),
		);
		$result = Access::verified_user_groups_for_users(array(20, 10, 30, 10, 0));
		self::assertSame(1, $db->calls);
		self::assertSame(
			array(
				10 => array(2, 5),
				20 => array(9),
				30 => array(),
			),
			$result
		);

		// Over-500 bound fails closed before querying.
		try {
			Access::verified_user_groups_for_users(range(1, 501));
			self::fail('Expected >500 user IDs to fail closed.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('too large', $error->getMessage());
		}
		self::assertSame(1, $db->calls);

		// Database error fails closed with RuntimeException.
		$db->errorOnQuery = 'connection lost';
		try {
			Access::verified_user_groups_for_users(array(10));
			self::fail('Expected database error to fail closed.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Authoritative user scopes could not be read', $error->getMessage());
		}

		// Invalid group_id row fails closed with RuntimeException.
		$db->errorOnQuery = '';
		$db->last_error = '';
		$db->rows = array(array('user_id' => 10, 'group_id' => 'not-an-int'));
		try {
			Access::verified_user_groups_for_users(array(10));
			self::fail('Expected malformed group row to fail closed.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('invalid group scope', strtolower($error->getMessage()));
		}
	}

	private static function bootstrap_session_digest(int $userId): string {
		$digest = new ReflectionMethod(Sensitive_Access::class, 'session_digest');
		return $digest->invoke(null, $userId, 'bootstrap');
	}

	private static function method_source(string $className, string $methodName): string {
		$method = new ReflectionMethod($className, $methodName);
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		return implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
	}

	/** @param list<string> $roles @param array<string,bool> $caps */
	private static function user(int $id, array $roles, array $caps): WP_User {
		$user = new WP_User($id);
		$user->roles = $roles;
		$user->caps = $caps;
		$user->allcaps = $caps;
		return $user;
	}
}
