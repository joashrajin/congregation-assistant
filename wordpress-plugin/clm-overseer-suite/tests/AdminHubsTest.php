<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Admin;
use CLM\OverseerSuite\Capabilities;
use PHPUnit\Framework\TestCase;

final class AdminHubsTest extends TestCase {
	private mixed $previousWpdb;

	protected function setUp(): void {
		$this->previousWpdb = $GLOBALS['wpdb'];
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_user_meta'] = array();
		$GLOBALS['clm_test_admin_menus'] = array();
		$GLOBALS['clm_test_admin_submenus'] = array();
		$GLOBALS['clm_test_removed_admin_submenus'] = array();
		$GLOBALS['clm_test_users_pages'] = array();
		$GLOBALS['clm_test_wp_die_calls'] = array();
		$GLOBALS['clm_test_options'] = array(
			'clm_overseer_suite_site_uuid' => '123e4567-e89b-42d3-a456-426614174000',
		);
		$_GET = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previousWpdb;
		$_GET = array();
	}

	public function test_full_scope_coordinator_sees_exactly_eight_domain_hubs_and_no_duplicate_users_page(): void {
		$this->configureScopedUser(
			101,
			array(Capabilities::ROLE_COORDINATOR),
			array_fill_keys(Capabilities::assignable(), true),
			array(1, 2),
			array(1, 2)
		);

		Admin::register_menus();

		$submenus = $GLOBALS['clm_test_admin_submenus'];
		$slugs = array_column($submenus, 'menu_slug');
		$titles = array_column($submenus, 'menu_title');

		self::assertCount(8, $submenus);
		self::assertSame(
			array(
				'clm-overseer',
				'clm-overseer-people',
				'clm-overseer-field-service',
				'clm-overseer-meetings',
				'clm-overseer-territories',
				'clm-overseer-care',
				'clm-overseer-reports',
				'clm-overseer-privacy',
			),
			$slugs
		);
		self::assertSame(
			array(
				'Overview',
				'People &amp; Groups',
				'Field Service',
				'Meetings &amp; Duties',
				'Territories',
				'Care &amp; Emergency',
				'Reports &amp; Analysis',
				'Privacy &amp; Access',
			),
			$titles
		);
		self::assertSame(array(), $GLOBALS['clm_test_users_pages'], 'Scoped overseers must not see a duplicate Users page.');
	}

	public function test_unscoped_site_administrator_sees_recovery_users_page_and_no_operational_hubs(): void {
		$this->configureScopedUser(
			102,
			array('administrator'),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::MANAGE_ACCESS => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
			),
			array(),
			array(1, 2)
		);

		Admin::register_menus();

		self::assertCount(1, $GLOBALS['clm_test_users_pages']);
		self::assertSame('clm-overseer-access', $GLOBALS['clm_test_users_pages'][0]['menu_slug']);
		self::assertSame('Congregation Assistant Access', $GLOBALS['clm_test_users_pages'][0]['menu_title']);
		self::assertContains('clm-overseer-access', array_column($GLOBALS['clm_test_admin_submenus'], 'menu_slug'));
		self::assertContains('clm-overseer-people', array_column($GLOBALS['clm_test_removed_admin_submenus'], 'submenu_slug'));
		self::assertNull(Admin::legacy_redirect_url('clm-overseer-access'), 'Recovery mode keeps clm-overseer-access directly accessible.');
	}

	public function test_group_overseer_sees_only_hubs_with_at_least_one_permitted_tab(): void {
		$this->configureScopedUser(
			103,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
				Capabilities::MANAGE_FIELD_SERVICE => true,
			),
			array(1),
			array(1, 2)
		);

		Admin::register_menus();

		$slugs = array_column($GLOBALS['clm_test_admin_submenus'], 'menu_slug');
		self::assertContains('clm-overseer', $slugs);
		self::assertContains('clm-overseer-people', $slugs);
		self::assertContains('clm-overseer-field-service', $slugs);
		self::assertContains('clm-overseer-territories', $slugs);
		self::assertContains('clm-overseer-reports', $slugs);
		self::assertNotContains('clm-overseer-meetings', $slugs);
		self::assertNotContains('clm-overseer-care', $slugs);
		self::assertNotContains('clm-overseer-privacy', $slugs);
		self::assertSame(array(), $GLOBALS['clm_test_users_pages']);
	}

	/** Reports & Analysis: Coordinator, Secretary, and Service Overseer share the top-level Statistics tab; a group overseer or partial-scope account is denied. */
	public function test_statistics_is_a_reports_hub_tab_for_coordinator_secretary_and_service_overseer_only(): void {
		$tabs = static function (): array {
			$_GET = array('page' => 'clm-overseer-reports');
			return array_column((new ReflectionMethod(Admin::class, 'hub_tab_descriptors'))->invoke(null, 'reports'), 'label', 'key');
		};
		// The exact profile of a role: that tells the Service Overseer's account from a group overseer's.
		$profile = static fn(array $caps): array => array_merge(array_fill_keys(Capabilities::all(), false), array_fill_keys($caps, true));
		$module = new ReflectionMethod(Admin::class, 'current_module');

		$this->configureScopedUser(121, array(Capabilities::ROLE_SERVICE_OVERSEER), $profile(Capabilities::service_overseer_defaults()), array(1, 2), array(1, 2));
		self::assertSame(array('analysis' => 'Analysis', 'statistics' => 'Statistics'), $tabs());
		self::assertSame('analysis', $module->invoke(null), 'The page still opens where it did.');
		$_GET['tab'] = 'statistics';
		self::assertSame('statistics', $module->invoke(null));
		ob_start();
		Admin::render_app();
		$serviceOverseerPage = (string) ob_get_clean();
		self::assertSame(array(), $GLOBALS['clm_test_wp_die_calls']);
		self::assertStringContainsString('data-module="statistics"', $serviceOverseerPage);

		$this->configureScopedUser(122, array(Capabilities::ROLE_SERVICE_OVERSEER), $profile(Capabilities::service_overseer_defaults()), array(1), array(1, 2));
		self::assertSame(array('analysis' => 'Analysis'), $tabs(), 'Not with a group missing.');
		$_GET['tab'] = 'statistics';
		try {
			Admin::render_app();
			self::fail('A Service Overseer missing an active group must be denied Statistics.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('permission', $error->getMessage());
		}
		self::assertSame(403, $GLOBALS['clm_test_wp_die_calls'][0]['args']['response'] ?? null);
		$GLOBALS['clm_test_wp_die_calls'] = array();

		$this->configureScopedUser(123, array(Capabilities::ROLE_GROUP_OVERSEER), $profile(Capabilities::overseer_defaults()), array(1, 2), array(1, 2));
		self::assertSame(array('analysis' => 'Analysis'), $tabs(), 'Not for a group overseer with every group.');
		$_GET['tab'] = 'statistics';
		self::assertSame('analysis', $module->invoke(null));
		try {
			Admin::render_app();
			self::fail('A group overseer must be denied Statistics.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('permission', $error->getMessage());
		}
		self::assertSame(403, $GLOBALS['clm_test_wp_die_calls'][0]['args']['response'] ?? null);
		$GLOBALS['clm_test_wp_die_calls'] = array();

		foreach (array(
			124 => array(Capabilities::ROLE_SECRETARY, Capabilities::secretary_defaults()),
			125 => array(Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults()),
		) as $userId => [$role, $defaults]) {
			$this->configureScopedUser($userId, array($role), $profile($defaults), array(1, 2), array(1, 2));
			self::assertSame(
				array('records' => 'Congregation Records', 'analysis' => 'Analysis', 'statistics' => 'Statistics'),
				$tabs(),
				$role . ' sees Statistics as a top-level Reports hub tab.'
			);
			$_GET['tab'] = 'statistics';
			ob_start();
			Admin::render_app();
			$page = (string) ob_get_clean();
			self::assertSame(array(), $GLOBALS['clm_test_wp_die_calls'], $role . ' opens Statistics without wp_die.');
			self::assertStringContainsString('data-module="statistics"', $page);
			self::assertSame('statistics', $module->invoke(null), 'The script starts on statistics directly for ' . $role . '.');
		}

		// A Secretary missing an active group cannot open Statistics.
		$this->configureScopedUser(126, array(Capabilities::ROLE_SECRETARY), $profile(Capabilities::secretary_defaults()), array(1), array(1, 2));
		self::assertSame(array('records' => 'Congregation Records', 'analysis' => 'Analysis'), $tabs(), 'Not for a Secretary missing an active group.');
		$_GET['tab'] = 'statistics';
		try {
			Admin::render_app();
			self::fail('A Secretary missing an active group must be denied Statistics.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('permission', $error->getMessage());
		}
		self::assertSame(403, $GLOBALS['clm_test_wp_die_calls'][0]['args']['response'] ?? null);
	}

	public function test_every_tab_opens_its_own_screen_from_its_address(): void {
		// The exact profile of the role: only that may post notices.
		$caps = array_merge(array_fill_keys(Capabilities::all(), false), array_fill_keys(Capabilities::coordinator_defaults(), true));
		$this->configureScopedUser(109, array(Capabilities::ROLE_COORDINATOR), $caps, array(1), array(1));
		$module = new ReflectionMethod(Admin::class, 'current_module');
		$allowed = new ReflectionMethod(Admin::class, 'hub_allowed_tabs');
		$opened = array();
		foreach ((new ReflectionClass(Admin::class))->getConstant('HUBS') as $hubKey => $hub) {
			foreach ($allowed->invoke(null, $hubKey) as $tab) {
				$_GET = array('page' => $hub['page'], 'tab' => $tab);
				self::assertSame($tab, $module->invoke(null), $hub['page'] . ' must open its tab ' . $tab . '.');
				$opened[] = $tab;
			}
		}
		self::assertContains('announcements', $opened);
		$_GET = array('page' => 'clm-overseer');
		self::assertSame('dashboard', $module->invoke(null));
		$_GET = array('page' => 'clm-overseer', 'tab' => 'groups');
		self::assertSame('dashboard', $module->invoke(null), 'A tab of another section is not opened here.');
	}

	public function test_legacy_urls_redirect_to_their_matching_domain_hub_and_tab(): void {
		$this->configureScopedUser(
			104,
			array(Capabilities::ROLE_COORDINATOR),
			array_fill_keys(Capabilities::assignable(), true),
			array(1),
			array(1)
		);

		$expected = array(
			'clm-overseer-groups'                 => 'page=clm-overseer-people&tab=groups',
			'clm-overseer-participants'           => 'page=clm-overseer-people&tab=participants',
			'clm-overseer-field-service-meetings' => 'page=clm-overseer-field-service&tab=field-service-meetings',
			'clm-overseer-service-schedule'       => 'page=clm-overseer-field-service&tab=service-schedule',
			'clm-overseer-schedule'               => 'page=clm-overseer-meetings&tab=schedule',
			'clm-overseer-talks'                  => 'page=clm-overseer-meetings&tab=talks',
			'clm-overseer-support'                => 'page=clm-overseer-meetings&tab=support',
			'clm-overseer-hall-duties'            => 'page=clm-overseer-meetings&tab=hall-duties',
			'clm-overseer-territory-dashboard'    => 'page=clm-overseer-territories&tab=territory-dashboard',
			'clm-overseer-territory-progress'     => 'page=clm-overseer-territories&tab=territory-progress',
			'clm-overseer-territory-record'       => 'page=clm-overseer-territories&tab=territory-record',
			'clm-overseer-shepherding'            => 'page=clm-overseer-care&tab=shepherding',
			'clm-overseer-emergency'              => 'page=clm-overseer-care&tab=emergency',
			'clm-overseer-records'                => 'page=clm-overseer-reports&tab=records',
			'clm-overseer-analysis'               => 'page=clm-overseer-reports&tab=analysis',
			'clm-overseer-privacy-notice'         => 'page=clm-overseer-privacy&tab=privacy-notice',
			'clm-overseer-settings'               => 'page=clm-overseer-privacy&tab=settings',
			'clm-overseer-audit'                  => 'page=clm-overseer-privacy&tab=audit',
			'clm-overseer-access'                 => 'page=clm-overseer-privacy&tab=access',
			'clm-overseer-mobile'                 => 'page=clm-overseer-privacy&tab=mobile',
		);

		foreach ($expected as $legacyPage => $queryFragment) {
			$redirect = Admin::legacy_redirect_url($legacyPage);
			self::assertNotNull($redirect, $legacyPage . ' must resolve to a hub redirect.');
			self::assertStringContainsString('admin.php?' . $queryFragment, $redirect);
		}

		self::assertNull(Admin::legacy_redirect_url('clm-overseer'));
		self::assertNull(Admin::legacy_redirect_url('clm-overseer-territories'));
		self::assertNull(Admin::legacy_redirect_url('clm-overseer-field-service'));
		self::assertNull(Admin::legacy_redirect_url('clm-overseer-unknown-slug'));
	}

	/**
	 * Follows wp-admin/admin.php: menu.php fires admin_menu, then refuses (403) any ?page=
	 * that is not registered, and only then does admin.php fire admin_init.
	 *
	 * @return array{0:string,1:?string} What WordPress did ('redirect', 'refused' or 'opened') and the redirect address.
	 */
	private function openAdminPage(string $page): array {
		$_GET = array('page' => $page);
		$GLOBALS['clm_test_admin_menus'] = array();
		$GLOBALS['clm_test_admin_submenus'] = array();
		$GLOBALS['clm_test_users_pages'] = array();
		$GLOBALS['clm_test_redirects'] = array();
		try {
			do_action('admin_menu');
			$registered = array_merge(
				array_column($GLOBALS['clm_test_admin_menus'], 'menu_slug'),
				array_column($GLOBALS['clm_test_admin_submenus'], 'menu_slug'),
				array_column($GLOBALS['clm_test_users_pages'], 'menu_slug')
			);
			if (! in_array($page, $registered, true)) {
				return array('refused', null);
			}
			do_action('admin_init');
		} catch (RuntimeException $redirect) {
			self::assertStringStartsWith('redirect: ', $redirect->getMessage());
			return array('redirect', $GLOBALS['clm_test_redirects'][0]['location']);
		}
		return array('opened', null);
	}

	public function test_old_bookmarks_are_redirected_before_wordpress_refuses_the_unregistered_page(): void {
		$originalActions = $GLOBALS['clm_test_actions'] ?? array();
		$GLOBALS['clm_test_actions'] = array();
		try {
			Admin::register();
			$this->configureScopedUser(108, array(Capabilities::ROLE_COORDINATOR), array_fill_keys(Capabilities::assignable(), true), array(1), array(1));

			$tabs = array();
			foreach ((new ReflectionClass(Admin::class))->getConstant('HUBS') as $hub) {
				foreach ($hub['tabs'] as $tab) {
					$tabs[$tab] = $hub['page'];
				}
			}
			$checked = 0;
			foreach ($tabs as $tab => $hubPage) {
				$old = 'dashboard' === $tab ? 'clm-overseer' : 'clm-overseer-' . $tab;
				if (in_array($old, array_values($tabs), true)) {
					// Overview, Field Service and Territories kept their address as a hub.
					self::assertSame(array('opened', null), $this->openAdminPage($old), $old);
					continue;
				}
				list($outcome, $location) = $this->openAdminPage($old);
				self::assertSame('redirect', $outcome, $old . ' must be redirected before WordPress refuses it.');
				self::assertStringContainsString('admin.php?page=' . $hubPage . '&tab=' . $tab, (string) $location);
				++$checked;
			}
			self::assertSame(24, $checked);
			self::assertSame(302, $GLOBALS['clm_test_redirects'][0]['status']);

			// A slug the plugin never had is left to WordPress, and so is an account without console access.
			self::assertSame(array('refused', null), $this->openAdminPage('clm-overseer-unknown-slug'));
			$this->configureScopedUser(109, array('subscriber'), array(), array(), array(1));
			self::assertSame(array('refused', null), $this->openAdminPage('clm-overseer-participants'));

			// Access recovery keeps its own registered Set Up Access page.
			$this->configureScopedUser(110, array('administrator'), array(Capabilities::ACCESS_CONSOLE => true, Capabilities::MANAGE_ACCESS => true), array(), array(1));
			self::assertSame(array('opened', null), $this->openAdminPage('clm-overseer-access'));
		} finally {
			$GLOBALS['clm_test_actions'] = $originalActions;
			unset($GLOBALS['clm_test_redirects']);
		}
	}

	public function test_render_app_enforces_exact_tab_permission_server_side(): void {
		$this->configureScopedUser(
			105,
			array(Capabilities::ROLE_GROUP_OVERSEER),
			array(
				Capabilities::ACCESS_CONSOLE => true,
				Capabilities::VIEW_GROUP_MEMBERS => true,
			),
			array(1),
			array(1, 2)
		);

		$_GET = array(
			'page' => 'clm-overseer-territories',
			'tab'  => 'territory-progress',
		);

		try {
			Admin::render_app();
			self::fail('Expected unauthorized territory-progress tab to be rejected.');
		} catch (RuntimeException $e) {
			self::assertStringContainsString('do not have permission', $e->getMessage());
		}

		self::assertNotEmpty($GLOBALS['clm_test_wp_die_calls']);
		self::assertSame(403, $GLOBALS['clm_test_wp_die_calls'][0]['args']['response']);
	}

	public function test_every_old_address_opens_the_same_screen_for_exactly_the_same_accounts(): void {
		$admin = new ReflectionClass(Admin::class);
		$modules = $admin->getConstant('MODULES');
		$permission = $admin->getMethod('module_permission');

		// One account per capability, each holding only that one beside console access.
		$accounts = array('console only' => array());
		foreach (Capabilities::assignable() as $capability) {
			$accounts[$capability] = array($capability => true);
		}
		$userId = 500;
		foreach ($accounts as $name => $caps) {
			$this->configureScopedUser(++$userId, array('subscriber'), $caps + array(Capabilities::ACCESS_CONSOLE => true), array(1), array(1, 2));
			$GLOBALS['clm_test_admin_submenus'] = array();
			Admin::register_menus();
			$registered = array_column($GLOBALS['clm_test_admin_submenus'], 'menu_slug');

			foreach (array_keys($modules) + array(999 => 'access') as $module) {
				$old = 'dashboard' === $module ? 'clm-overseer' : 'clm-overseer-' . $module;
				$allowed = 'access' === $module
					? current_user_can(Capabilities::MANAGE_ACCESS)
					: true === $permission->invoke(null, $modules[$module]);

				$url = Admin::legacy_redirect_url($old);
				$query = array('page' => $old);
				if (null !== $url) {
					parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
				}
				$_GET = $query;
				$mounted = null;
				// WordPress itself refuses a page that was not registered for the account.
				if (in_array($query['page'], $registered, true)) {
					ob_start();
					try {
						Admin::render_app();
						preg_match('/data-module="([^"]*)"/', (string) ob_get_contents(), $match);
						$mounted = $match[1] ?? null;
					} catch (RuntimeException $refused) {
						$mounted = null;
					} finally {
						ob_end_clean();
					}
				}
				self::assertSame($allowed, $module === $mounted, "$name opening $old mounted " . var_export($mounted, true));
			}
			$_GET = array();
		}
	}

	public function test_a_redirected_bookmark_keeps_its_other_query_values(): void {
		$this->configureScopedUser(106, array(Capabilities::ROLE_COORDINATOR), array_fill_keys(Capabilities::assignable(), true), array(1), array(1));

		$url = (string) Admin::legacy_redirect_url('clm-overseer-audit', array('page' => 'clm-overseer-audit', 'tab' => 'other', 'from' => 'a b&c', 'ids' => array('1')));

		self::assertStringContainsString('page=clm-overseer-privacy&tab=audit&from=a%20b%26c&ids%5B0%5D=1', $url);
	}

	public function test_old_hub_named_bookmarks_still_open_their_own_screen(): void {
		$this->configureScopedUser(107, array(Capabilities::ROLE_COORDINATOR), array_fill_keys(Capabilities::assignable(), true), array(1), array(1));

		foreach (array('territories', 'field-service') as $module) {
			$_GET = array('page' => 'clm-overseer-' . $module);
			ob_start();
			Admin::render_app();
			self::assertStringContainsString('data-module="' . $module . '"', (string) ob_get_clean());
		}
	}

	/**
	 * @param list<string> $roles
	 * @param array<string,bool> $caps
	 * @param list<int> $userGroupIds
	 * @param list<int> $activeGroupIds
	 */
	private function configureScopedUser(
		int $userId,
		array $roles,
		array $caps,
		array $userGroupIds,
		array $activeGroupIds
	): void {
		$db = new class($userGroupIds, $activeGroupIds) {
			public string $prefix = 'wp_';
			public string $last_error = '';
			/** @var list<int> */
			public array $groupIds;
			/** @var list<int> */
			public array $activeGroupIds;

			/**
			 * @param list<int> $groupIds
			 * @param list<int> $activeGroupIds
			 */
			public function __construct(array $groupIds, array $activeGroupIds) {
				$this->groupIds = $groupIds;
				$this->activeGroupIds = $activeGroupIds;
			}

			public function prepare(string $query, mixed ...$args): string {
				unset($args);
				return $query;
			}

			/** @return list<int> */
			public function get_col(string $query): array {
				if (str_contains($query, 'SELECT id FROM %i WHERE active = 1')) {
					return $this->activeGroupIds;
				}
				return $this->groupIds;
			}

			public function get_var(string $query): mixed {
				unset($query);
				return null;
			}

			/** @return list<array<string,mixed>> */
			public function get_results(string $query, mixed $output = null): array {
				unset($query, $output);
				return array();
			}
		};
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['clm_test_current_user_id'] = $userId;
		$GLOBALS['clm_test_users'][$userId] = new WP_User($userId, $roles, $caps);
		Access::refresh_user_groups($userId);
	}
}
