<?php

declare(strict_types=1);

use CLM\OverseerSuite\Admin;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Emergency;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Rest\Routes;
use PHPUnit\Framework\TestCase;

if (! function_exists('sanitize_text_field')) {
	function sanitize_text_field(mixed $value): string {
		return trim(strip_tags((string) $value));
	}
}

if (! function_exists('sanitize_textarea_field')) {
	function sanitize_textarea_field(mixed $value): string {
		return trim(strip_tags((string) $value));
	}
}

final class DomainRegressionWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	/** @var string[] */
	public array $queries = array();
	/** @var array<int,array<string,mixed>|null> */
	public array $rows = array();
	public mixed $var_result = null;
	public bool $fail_var_read = false;

	public function prepare(string $query, mixed ...$args): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%(?:%|i|[dfs])/',
			static function (array $match) use ($args, &$index): string {
				if ('%%' === $match[0]) {
					return '%';
				}
				$value = $args[$index++] ?? '';
				return '%i' === $match[0] ? '`' . str_replace('`', '``', (string) $value) . '`' : $match[0];
			},
			$query
		);
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, mixed $output = null): ?array {
		unset($output);
		$this->queries[] = $query;
		return array_shift($this->rows);
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if ($this->fail_var_read) {
			$this->last_error = 'forced dependency read failure';
		}
		return $this->var_result;
	}
}

final class DomainRegressionTest extends TestCase {
	private object $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_public_emergency_record_is_locked_and_rejected_before_manual_update(): void {
		$db = new DomainRegressionWpdb();
		$db->rows[] = array(
			'id' => 'record-1',
			'source' => 'public_form',
		);
		$GLOBALS['wpdb'] = $db;

		try {
			$this->invoke(Emergency::class, 'locked_record_for_manual_update', 'family-1');
			self::fail('Expected the public-form record to be immutable.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('public_record_immutable', $error->error_code());
		}

		self::assertCount(1, $db->queries);
		self::assertStringContainsString('SELECT id, source', $db->queries[0]);
		self::assertStringContainsString('wp_clm_emergency_records', $db->queries[0]);
		self::assertStringContainsString('FOR UPDATE', $db->queries[0]);
	}

	public function test_emergency_api_uses_compatibility_safe_method_names(): void {
		self::assertTrue(method_exists(Emergency::class, 'list_families'));
		self::assertTrue(method_exists(Emergency::class, 'get_family'));
		self::assertFalse(method_exists(Emergency::class, 'families'));
		self::assertFalse(method_exists(Emergency::class, 'family'));
	}

	public function test_family_move_dependency_checks_are_nonlocking_and_fail_closed(): void {
		$db = new DomainRegressionWpdb();
		$GLOBALS['wpdb'] = $db;

		self::assertFalse($this->invoke(Emergency::class, 'has_group_bound_data', 'family-1'));
		self::assertCount(5, $db->queries);
		foreach ($db->queries as $query) {
			self::assertStringNotContainsString('FOR UPDATE', $query);
		}

		$db->queries = array();
		$db->fail_var_read = true;
		try {
			$this->invoke(Emergency::class, 'has_group_bound_data', 'family-1');
			self::fail('Expected a dependency read error to abort the family move.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('dependencies', strtolower($error->getMessage()));
		}
		self::assertCount(1, $db->queries);
	}

	public function test_departed_participant_may_change_an_existing_report_but_not_create_one(): void {
		$departed = array(
			'active'     => 0,
			'leave_date' => '2030-07-15',
		);
		$this->invoke(Field_Service::class, 'assert_report_write_allowed', $departed, array('id' => 'report-1'), '2030-07-01', '2030-07-31');
		$this->addToAssertionCount(1);

		try {
			$this->invoke(Field_Service::class, 'assert_report_write_allowed', $departed, null, '2030-07-01', '2030-07-31');
			self::fail('Expected a new report for a departed participant to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
			self::assertSame('participant_not_found', $error->error_code());
		}

		$inactive = array('active' => 0);
		$this->invoke(Field_Service::class, 'assert_report_write_allowed', $inactive, null, '2030-07-01', '2030-07-31');
		$this->addToAssertionCount(1);

		$future_inactive = array(
			'active'    => 0,
			'join_date' => '2030-08-01',
		);
		try {
			$this->invoke(Field_Service::class, 'assert_report_write_allowed', $future_inactive, null, '2030-07-01', '2030-07-31');
			self::fail('Expected a new report for a future-joined inactive participant to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(404, $error->status());
			self::assertSame('participant_not_found', $error->error_code());
		}
	}

	public function test_field_service_clear_requires_an_explicit_boolean_value(): void {
		self::assertFalse($this->invoke(Field_Service::class, 'clear_requested', array()));
		self::assertFalse($this->invoke(Field_Service::class, 'clear_requested', array('clear' => false)));
		self::assertFalse($this->invoke(Field_Service::class, 'clear_requested', array('clear' => 0)));
		self::assertTrue($this->invoke(Field_Service::class, 'clear_requested', array('clear' => true)));
		self::assertTrue($this->invoke(Field_Service::class, 'clear_requested', array('clear' => 1)));

		foreach (array('false', 2, array(), new stdClass()) as $value) {
			try {
				$this->invoke(Field_Service::class, 'clear_requested', array('clear' => $value));
				self::fail('Expected an ambiguous destructive decision to be rejected.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_request', $error->error_code());
				self::assertStringContainsString('clear must be a boolean', $error->getMessage());
			}
		}
	}

	public function test_participant_partial_membership_dates_preserve_a_valid_range(): void {
		$current = array(
			'join_date' => '2026-07-01',
			'leave_date' => '2026-07-31',
		);

		self::assertSame(
			array('leave_date' => '2026-07-01'),
			$this->invoke(Participants::class, 'validated', array('leaveDate' => '2026-07-01'), false, $current)
		);
		self::assertSame(
			array('join_date' => '2026-07-31'),
			$this->invoke(Participants::class, 'validated', array('joinDate' => '2026-07-31'), false, $current)
		);

		foreach (
			array(
				array('joinDate' => '2026-08-01'),
				array('leaveDate' => '2026-06-30'),
			) as $patch
		) {
			try {
				$this->invoke(Participants::class, 'validated', $patch, false, $current);
				self::fail('Expected a partial update to preserve a valid membership range.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_request', $error->error_code());
				self::assertStringContainsString('cannot leave before they join', $error->getMessage());
			}
		}
	}

	public function test_departed_participant_cannot_be_reactivated_without_clearing_the_departure(): void {
		$current = array(
			'active'     => 0,
			'join_date'  => '2029-01-01',
			'leave_date' => '2029-12-31',
		);

		try {
			$this->invoke( Participants::class, 'validated', array( 'active' => true ), false, $current );
			self::fail( 'Expected a departed participant to require an explicit restoration.' );
		} catch ( Domain_Error $error ) {
			self::assertSame( 409, $error->status() );
			self::assertSame( 'participant_departure_must_be_cleared', $error->error_code() );
		}

		self::assertSame(
			array(
				'leave_date' => null,
				'active'     => 1,
			),
			$this->invoke( Participants::class, 'validated', array( 'active' => true, 'leaveDate' => null ), false, $current )
		);
	}

	public function test_support_role_changes_take_the_common_week_lock(): void {
		$db = new DomainRegressionWpdb();
		$db->rows[] = array(
			'id' => 'week-1',
			'week_date' => '2026-07-09',
		);
		$GLOBALS['wpdb'] = $db;

		$week = $this->invoke(Support_Roster::class, 'locked_week_row', 'week-1');

		self::assertSame('week-1', $week['id']);
		self::assertCount(1, $db->queries);
		self::assertStringContainsString('wp_clm_meeting_weeks', $db->queries[0]);
		self::assertStringContainsString('FOR UPDATE', $db->queries[0]);

		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Support_Roster.php');
		$set = substr($source, (int) strpos($source, 'public static function set'), (int) strpos($source, 'public static function auto_assign') - (int) strpos($source, 'public static function set'));
		self::assertLessThan(strpos($set, 'SELECT * FROM %i'), strpos($set, 'self::locked_week_row'));
		self::assertStringContainsString('BINARY role <> BINARY %s LIMIT 1 FOR UPDATE', $set);
	}

	public function test_territory_reopen_uses_territory_first_lock_order_and_rejects_an_open_peer(): void {
		$db = new DomainRegressionWpdb();
		$db->rows = array(
			array(
				'id' => 'territory-1',
				'group_id' => 7,
			),
			array(
				'id' => 'assignment-1',
				'territory_id' => 'territory-1',
				'group_id' => 7,
			),
		);
		$GLOBALS['wpdb'] = $db;

		$context = $this->invoke(Territories::class, 'locked_assignment_context', 'territory-1', 'assignment-1');
		self::assertSame('territory-1', $context[0]['id']);
		self::assertSame('assignment-1', $context[1]['id']);
		self::assertStringContainsString('wp_clm_territories', $db->queries[0]);
		self::assertStringContainsString('FOR UPDATE', $db->queries[0]);
		self::assertStringContainsString('wp_clm_territory_assignments', $db->queries[1]);
		self::assertStringContainsString('FOR UPDATE', $db->queries[1]);

		$db->var_result = 'assignment-2';
		try {
			$this->invoke(Territories::class, 'assert_reopen_slot_available', 'territory-1', 'assignment-1');
			self::fail('Expected reopening to reject another open assignment.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('slot_conflict', $error->error_code());
		}
		$query = end($db->queries);
		self::assertIsString($query);
		self::assertStringContainsString('id <> %s', $query);
		self::assertStringContainsString('date_completed IS NULL', $query);
		self::assertStringContainsString('FOR UPDATE', $query);
	}

	public function test_coverage_aggregate_excludes_ineligible_territories(): void {
		$method = new ReflectionMethod(Territories::class, 'overview_assignment_state');
		$lines = file($method->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

		self::assertStringContainsString("t.status = 'active'", $source);
		self::assertStringContainsString('t.is_exception = 0', $source);
		self::assertStringContainsString('a.service_year = %s AND a.date_completed IS NOT NULL', $source);
	}

	public function test_assignment_date_change_cannot_move_past_existing_completion(): void {
		try {
			$this->invoke(Territories::class, 'assert_assignment_dates', '2026-08-01', '2026-07-31');
			self::fail('Expected an assignment date after completion to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame('invalid_request', $error->error_code());
		}

		$this->invoke(Territories::class, 'assert_assignment_dates', '2026-08-01', null);
		$this->addToAssertionCount(1);
	}

	public function test_strict_deletion_boolean_rejects_text_and_missing_values(): void {
		self::assertFalse($this->invoke(Routes::class, 'required_boolean', array('deleteRecord' => false), 'deleteRecord'));
		self::assertTrue($this->invoke(Routes::class, 'required_boolean', array('deleteRecord' => true), 'deleteRecord'));

		foreach (array(array('deleteRecord' => 'false'), array()) as $body) {
			try {
				$this->invoke(Routes::class, 'required_boolean', $body, 'deleteRecord');
				self::fail('Expected a non-boolean deletion decision to be rejected.');
			} catch (Domain_Error $error) {
				self::assertSame('invalid_request', $error->error_code());
			}
		}
	}

	public function test_ui_and_domain_limits_share_the_storage_contracts(): void {
		$values = $this->invoke(
			Territories::class,
			'values',
			array('locality' => str_repeat('a', 190)),
			false,
			'territory-1',
			7,
			array()
		);
		self::assertSame(190, strlen($values['locality']));

		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		self::assertStringContainsString("min: 2000, max: 2200", $source);
		// The event label keeps its 190-character limit; other attributes (such as a hint) may follow.
		self::assertStringContainsString("input('label', row?.label || '', 'text', { required: true, maxlength: 190", $source);
		self::assertStringContainsString("input('title', start.title, 'text', { maxlength: 200 })", $source);
		self::assertStringContainsString("input('speakerName', start.speakerName, 'text', { maxlength: 120 })", $source);
		self::assertStringContainsString("input('speakerCongregation', row?.speakerCongregation, 'text', { maxlength: 120 })", $source);
		self::assertStringContainsString("input('locality', row?.locality || '', 'text', { maxlength: 190 })", $source);
	}

	public function test_text_limits_count_multibyte_characters_without_truncation(): void {
		$valid = str_repeat('é', 190);
		self::assertSame($valid, Input::text($valid, 190, 'locality'));
		self::assertSame("é\né", Input::textarea("é\né", 3, 'notes'));

		foreach (
			array(
				static fn (): string => Input::text(str_repeat('é', 191), 190, 'locality'),
				static fn (): string => Input::textarea(str_repeat('界', 4), 3, 'notes'),
			) as $operation
		) {
			try {
				$operation();
				self::fail('Expected overlength normalized text to be rejected.');
			} catch (Domain_Error $error) {
				self::assertStringContainsString('must not exceed', $error->getMessage());
			}
		}
	}

	public function test_analysis_requires_member_view_capability_in_menu_and_route(): void {
		$constant = (new ReflectionClass(Admin::class))->getReflectionConstant('MODULES');
		self::assertNotFalse($constant);
		$modules = $constant->getValue();
		self::assertSame('clm_view_group_members', $modules['analysis']['capability']);

		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString("self::route( '/analysis', 'GET', 'clm_view_group_members'", $source);
	}

	public function test_territory_dashboard_is_manager_only_and_cards_keep_the_narrow_permission_policy(): void {
		$constant = (new ReflectionClass(Admin::class))->getReflectionConstant('MODULES');
		self::assertNotFalse($constant);
		$modules = $constant->getValue();

		self::assertSame(Capabilities::MANAGE_TERRITORIES, $modules['territory-dashboard']['capability']);
		self::assertSame(array(Special_Assignments::class, 'territory_module_permission'), $modules['territory-dashboard']['permission']);
		self::assertSame(Capabilities::MANAGE_TERRITORIES, $modules['territory-progress']['capability']);
		self::assertSame(array(Special_Assignments::class, 'territory_module_permission'), $modules['territory-progress']['permission']);
		self::assertSame(Capabilities::ACCESS_CONSOLE, $modules['territories']['capability']);
		self::assertSame('Territory Admin', $modules['territories']['title']);
		self::assertSame(
			array(Territories::class, 'assigned_cards_permission'),
			$modules['territories']['permission']
		);

		$title = new ReflectionMethod(Admin::class, 'module_title');
		self::assertSame('Territory Dashboard', $title->invoke(null, 'territory-dashboard'));
		self::assertSame('Territory Progress', $title->invoke(null, 'territory-progress'));
		$originalUserId = $GLOBALS['clm_test_current_user_id'];
		$managerId = 991201;
		$viewerId = 991202;
		$GLOBALS['clm_test_users'][$managerId] = new WP_User(
			$managerId,
			array(),
			array(Capabilities::MANAGE_TERRITORIES => true)
		);
		$GLOBALS['clm_test_users'][$viewerId] = new WP_User(
			$viewerId,
			array(),
			array(Capabilities::ACCESS_CONSOLE => true)
		);
		try {
			$GLOBALS['clm_test_current_user_id'] = $managerId;
			self::assertSame('Territory Admin', $title->invoke(null, 'territories'));
			$GLOBALS['clm_test_current_user_id'] = $viewerId;
			self::assertSame('Assigned Territories', $title->invoke(null, 'territories'));
		} finally {
			$GLOBALS['clm_test_current_user_id'] = $originalUserId;
			unset($GLOBALS['clm_test_users'][$managerId], $GLOBALS['clm_test_users'][$viewerId]);
		}

		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		self::assertStringContainsString("get_param( 'includeRecentlyCompleted' )", $routes);
		self::assertStringContainsString("Input::boolean( \$r->get_param( 'includeRecentlyCompleted' )", $routes);
	}

	public function test_audit_console_exposes_bounded_pagination_controls(): void {
		$server = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Oversight.php');
		$client = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');

		self::assertStringContainsString('$per_page + 1', $server);
		self::assertMatchesRegularExpression("/'hasMore'\s+=> \\\$more/", $server);
		self::assertStringContainsString("new URLSearchParams({ per_page: '100', page: String(page) })", $client);
		self::assertStringContainsString("button('Next'", $client);
	}

	public function test_admin_dialog_traps_focus_and_access_contract_has_no_unused_field(): void {
		$client = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		$oversight = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Oversight.php');

		self::assertStringContainsString("event.key === 'Tab'", $client);
		self::assertStringContainsString('previouslyFocused?.isConnected', $client);
		self::assertStringNotContainsString('revokeSessions', $client);
		self::assertStringNotContainsString('revokeSessions', $routes);
		self::assertStringContainsString('result?.sessionsRevoked && Number(user.id) === Number(config.user?.id)', $client);
		self::assertStringContainsString("node('h2', { text: 'Access saved' })", $client);
		self::assertStringContainsString('$eligible_users', $oversight);
	}

	public function test_group_management_exposes_accessible_persistent_ordering_and_safe_delete(): void {
		$client = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$styles = (string) file_get_contents(dirname(__DIR__) . '/assets/admin.css');
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		$groups = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Groups.php');

		self::assertStringContainsString("api('groups/order'", $client);
		self::assertStringContainsString("button('Move up'", $client);
		self::assertStringContainsString("button('Move down'", $client);
		self::assertStringContainsString("addEventListener('dragstart'", $client);
		self::assertStringContainsString("groupCollection(groups, true, renderAccess, true)", $client);
		self::assertStringContainsString("/unused`, { method: 'DELETE'", $client);
		self::assertStringContainsString('.clm-group-row.is-drop-before', $styles);
		self::assertStringContainsString("'/groups/order'", $routes);
		self::assertStringContainsString("'/groups/builder'", $routes);
		self::assertStringContainsString("'/groups/builder/push'", $routes);
		self::assertStringContainsString("'/groups/(?P<id>[A-Za-z0-9_-]{1,64})/unused'", $routes);
		self::assertStringContainsString('WHERE deleted_at IS NULL AND merged_into_group_id IS NULL ORDER BY display_order,id', $groups);
		self::assertStringContainsString('Installer::group_owned_tables()', $groups);
		// Since 0.1.233 both group lists say why Delete would be refused.
		$oversight = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Oversight.php');
		self::assertStringContainsString('Groups::delete_blocked_reasons( $unresolved_ids )', $oversight);
		self::assertStringContainsString("'deleteBlockedReason' => \$reason,", $oversight);
		self::assertStringContainsString('SELECT id, public_id, label, primary_participant_id, assistant_participant_id, display_order', $oversight);
		self::assertStringContainsString("api('groups?deleteChecks=1')", $client);
		self::assertStringContainsString("Groups::all( '1' === \$r->get_param( 'deleteChecks' ) )", $routes);
	}

	public function test_every_root_group_ownership_create_or_move_locks_the_active_target_before_the_owned_write(): void {
		$methods = array(
			array(Participants::class, 'create', '$wpdb->insert', 'Security::lock_active_group_for_write('),
			array(Participants::class, 'update_row', 'SELECT * FROM %i WHERE id = %s FOR UPDATE', 'Security::lock_active_group_for_write('),
			array(Emergency::class, 'store_new_family', '$wpdb->insert', 'Security::lock_active_group_for_write('),
			array(Emergency::class, 'store_family_changes', '$wpdb->update', 'Security::lock_active_group_for_write('),
			array(Territories::class, 'create', '$wpdb->insert', 'self::lock_active_territory_groups('),
			array(Territories::class, 'update', 'SELECT * FROM %i WHERE id = %s FOR UPDATE', 'self::lock_active_territory_groups('),
		);

		foreach ($methods as [$class, $methodName, $ownedRowNeedle, $groupLockNeedle]) {
			$method = new ReflectionMethod($class, $methodName);
			$lines = file($method->getFileName());
			self::assertIsArray($lines);
			$source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
			$groupLock = strpos($source, $groupLockNeedle);
			$ownedRowLockOrWrite = strpos($source, $ownedRowNeedle);
			self::assertIsInt($groupLock, $methodName);
			self::assertIsInt($ownedRowLockOrWrite, $methodName);
			self::assertLessThan($ownedRowLockOrWrite, $groupLock, $methodName);
		}

		$territoryLock = new ReflectionMethod(Territories::class, 'lock_active_territory_groups');
		$lines = file($territoryLock->getFileName());
		self::assertIsArray($lines);
		$source = implode('', array_slice($lines, $territoryLock->getStartLine() - 1, $territoryLock->getEndLine() - $territoryLock->getStartLine() + 1));
		self::assertStringContainsString('Security::lock_active_group_for_write(', $source);
	}

	public function test_admin_module_titles_are_translated_through_literal_strings(): void {
		$method = new ReflectionMethod(Admin::class, 'module_title');

		self::assertSame('Public Talks', $method->invoke(null, 'talks'));
		self::assertSame('Overview', $method->invoke(null, 'unknown'));
	}

	public function test_every_admin_menu_item_has_its_own_name(): void {
		$modules = (new ReflectionClassConstant(Admin::class, 'MODULES'))->getValue();
		$method  = new ReflectionMethod(Admin::class, 'module_title');
		$titles  = array();
		foreach ($modules as $slug => $module) {
			if ('dashboard' === $slug) {
				// The plugin's own page; WordPress lists it under the menu's name.
				continue;
			}
			$title = $method->invoke(null, $slug);
			if ('territories' !== $slug) {
				// "Territory Admin" reads "Assigned Territories" for someone without territory management.
				self::assertSame($module['title'], $title, "The $slug menu item shows a different name than it declares.");
			}
			self::assertNotSame('Overview', $title, "The $slug menu item fell back to \"Overview\".");
			$titles[] = $title;
		}
		self::assertSame($titles, array_values(array_unique($titles)), 'Two menu items share a name.');
	}

	private function invoke(string $class, string $method, mixed ...$args): mixed {
		return (new ReflectionMethod($class, $method))->invoke(null, ...$args);
	}
}
