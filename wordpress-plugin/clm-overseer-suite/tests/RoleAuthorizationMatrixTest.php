<?php

declare(strict_types=1);

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Rest\Controller;
use CLM\OverseerSuite\Rest\Routes;
use PHPUnit\Framework\TestCase;

if (! function_exists('register_rest_route')) {
	/** @param array<string,mixed> $args */
	function register_rest_route(string $namespace, string $route, array $args = array(), bool $override = false): bool {
		unset($override);
		$GLOBALS['clm_test_registered_rest_routes'][] = array(
			'namespace' => $namespace,
			'route' => $route,
			'args' => $args,
		);
		return true;
	}
}

/**
 * Resolve authoritative scopes for role permission-callback behaviour tests.
 */
final class RoleAuthorizationMatrixWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** @var array<string,array{query:string,args:list<mixed>}> */
	private array $prepared = array();

	/**
	 * @param list<int>           $activeGroups
	 * @param array<int,list<int>> $userGroups
	 */
	public function __construct(
		private readonly array $activeGroups,
		private readonly array $userGroups
	) {}

	public function prepare(string $query, mixed ...$args): string {
		$token = 'role_authorization_query_' . count($this->prepared);
		$this->prepared[$token] = array('query' => $query, 'args' => $args);
		return $token;
	}

	/** @return list<int> */
	public function get_col(string $token): array {
		$prepared = $this->prepared[$token] ?? array('query' => $token, 'args' => array());
		if (str_contains($prepared['query'], 'SELECT id FROM %i WHERE active = 1')) {
			return $this->activeGroups;
		}
		$userId = (int) end($prepared['args']);
		return $this->userGroups[$userId] ?? array();
	}
}

final class RoleAuthorizationMatrixTest extends TestCase {
	private mixed $previousWpdb;
	/** @var array<int,WP_User> */
	private array $previousUsers;
	private int $previousCurrentUserId;
	private bool $previousSsl;
	/** @var array<int,array<string,mixed>> */
	private array $previousUserMeta;

	protected function setUp(): void {
		$this->previousWpdb = $GLOBALS['wpdb'];
		$this->previousUsers = $GLOBALS['clm_test_users'];
		$this->previousCurrentUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->previousSsl = (bool) $GLOBALS['clm_test_ssl'];
		$this->previousUserMeta = (array) $GLOBALS['clm_test_user_meta'];
		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_current_user_id'] = 0;
		$GLOBALS['clm_test_ssl'] = true;
		$GLOBALS['clm_test_user_meta'] = array();
		$GLOBALS['clm_test_registered_rest_routes'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previousWpdb;
		$GLOBALS['clm_test_users'] = $this->previousUsers;
		$GLOBALS['clm_test_current_user_id'] = $this->previousCurrentUserId;
		$GLOBALS['clm_test_ssl'] = $this->previousSsl;
		$GLOBALS['clm_test_user_meta'] = $this->previousUserMeta;
		unset($GLOBALS['clm_test_registered_rest_routes']);
	}

	public function test_fixed_roles_are_allowed_and_denied_by_real_rest_permission_callbacks(): void {
		$capabilities = array(
			Capabilities::ACCESS_CONSOLE,
			Capabilities::VIEW_GROUP_MEMBERS,
			Capabilities::MANAGE_GROUP_MEMBERS,
			Capabilities::MANAGE_FIELD_SERVICE,
			Capabilities::EXPORT_GROUP_DATA,
			Capabilities::VIEW_EMERGENCY,
			Capabilities::MANAGE_EMERGENCY,
			Capabilities::EXPORT_EMERGENCY,
			Capabilities::MANAGE_MEETING_PROGRAM,
			Capabilities::MANAGE_SUPPORT_ROSTER,
			Capabilities::MANAGE_PUBLIC_TALKS,
			Capabilities::MANAGE_TERRITORIES,
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			Capabilities::MANAGE_SECURITY,
			Capabilities::VIEW_AUDIT,
			Capabilities::MANAGE_ACCESS,
		);
		$expected = array(
			Capabilities::ROLE_COORDINATOR => $capabilities,
			Capabilities::ROLE_SERVICE_OVERSEER => array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::VIEW_GROUP_MEMBERS,
				Capabilities::MANAGE_FIELD_SERVICE,
				Capabilities::MANAGE_TERRITORIES,
				Capabilities::MANAGE_SERVICE_SCHEDULE,
			),
			Capabilities::ROLE_SECRETARY => array(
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
			Capabilities::ROLE_GROUP_OVERSEER => array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::VIEW_GROUP_MEMBERS,
				Capabilities::MANAGE_FIELD_SERVICE,
			),
		);
		$userGroups = array();
		$userId = 980100;
		foreach ($expected as $role => $allowed) {
			++$userId;
			$caps = array_fill_keys($allowed, true);
			$caps[$role] = true;
			$GLOBALS['clm_test_users'][$userId] = new WP_User($userId, array($role), $caps);
			$userGroups[$userId] = Capabilities::ROLE_GROUP_OVERSEER === $role ? array(11) : array(11, 22);
		}
		$GLOBALS['wpdb'] = new RoleAuthorizationMatrixWpdb(array(11, 22), $userGroups);

		$userId = 980100;
		foreach ($expected as $role => $allowed) {
			++$userId;
			$GLOBALS['clm_test_current_user_id'] = $userId;
			foreach ($capabilities as $capability) {
				$permission = Controller::permission($capability);
				$result = $permission(new WP_REST_Request('GET', '/clm/v1/authorization-matrix'));
				if (in_array($capability, $allowed, true)) {
					self::assertTrue($result, $role . ' should allow ' . $capability);
				} else {
					self::assertInstanceOf(WP_Error::class, $result, $role . ' should deny ' . $capability);
					self::assertSame('clm_forbidden', $result->get_error_code(), $role . ' ' . $capability);
				}
			}
		}
	}

	public function test_representative_routes_enforce_the_documented_role_matrix(): void {
		$roleCapabilities = array(
			Capabilities::ROLE_COORDINATOR => array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::MANAGE_GROUP_MEMBERS,
				Capabilities::MANAGE_FIELD_SERVICE,
				Capabilities::MANAGE_MEETING_PROGRAM,
				Capabilities::MANAGE_SUPPORT_ROSTER,
				Capabilities::MANAGE_TERRITORIES,
				Capabilities::MANAGE_SERVICE_SCHEDULE,
				Capabilities::MANAGE_SECURITY,
				Capabilities::MANAGE_ACCESS,
			),
			Capabilities::ROLE_SERVICE_OVERSEER => array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::MANAGE_FIELD_SERVICE,
				Capabilities::MANAGE_TERRITORIES,
				Capabilities::MANAGE_SERVICE_SCHEDULE,
			),
			Capabilities::ROLE_SECRETARY => array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::MANAGE_GROUP_MEMBERS,
				Capabilities::MANAGE_FIELD_SERVICE,
				Capabilities::MANAGE_MEETING_PROGRAM,
				Capabilities::MANAGE_SERVICE_SCHEDULE,
			),
			Capabilities::ROLE_GROUP_OVERSEER => array(
				Capabilities::ACCESS_CONSOLE,
				Capabilities::MANAGE_FIELD_SERVICE,
			),
		);
		$userGroups = array();
		$userIds = array();
		$userId = 981100;
		foreach ($roleCapabilities as $role => $capabilities) {
			++$userId;
			$userIds[$role] = $userId;
			$caps = array_fill_keys($capabilities, true);
			$caps[$role] = true;
			$GLOBALS['clm_test_users'][$userId] = new WP_User($userId, array($role), $caps);
			$userGroups[$userId] = Capabilities::ROLE_GROUP_OVERSEER === $role ? array(11) : array(11, 22);
		}
		$GLOBALS['wpdb'] = new RoleAuthorizationMatrixWpdb(array(11, 22), $userGroups);

		Routes::routes();
		$cases = array(
			array('/groups/(?P<id>[A-Za-z0-9_-]{1,64})/combine', 'POST', array(Capabilities::ROLE_COORDINATOR)),
			array('/participants', 'POST', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY)),
			// The tick's own route: whoever chooses territory servants, not whoever edits publishers.
			array('/participants/(?P<id>[A-Za-z0-9_-]{1,64})/territory-servant', 'PUT', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER)),
			array('/service-schedule', 'GET', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_SECRETARY)),
			array('/service-schedule/archive', 'PUT', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_SECRETARY)),
			array('/service-schedule/revisions', 'GET', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_SECRETARY)),
			array('/service-schedule/revisions/(?P<id>[A-Za-z0-9_-]{1,64})/restore', 'POST', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_SECRETARY)),
			array('/field-service', 'GET', array_keys($roleCapabilities)),
			array('/weeks', 'GET', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY)),
			array('/schedule/months', 'GET', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY)),
			array('/schedule/compare', 'GET', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY)),
			array('/support', 'GET', array(Capabilities::ROLE_COORDINATOR)),
			array('/support/candidates', 'GET', array(Capabilities::ROLE_COORDINATOR)),
			array('/territories', 'GET', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER)),
			array('/territories/(?P<id>[A-Za-z0-9_-]{1,64})/road-lookup', 'POST', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER)),
			array('/territories/assigned', 'GET', array(Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER, Capabilities::ROLE_GROUP_OVERSEER)),
			array('/settings', 'GET', array(Capabilities::ROLE_COORDINATOR)),
			array('/access/users', 'GET', array(Capabilities::ROLE_COORDINATOR)),
			array('/access/participants', 'GET', array(Capabilities::ROLE_COORDINATOR)),
			array('/access/users/(?P<user_id>\d+)/participant-link', 'PUT', array(Capabilities::ROLE_COORDINATOR)),
		);
		foreach ($cases as [$path, $method, $allowedRoles]) {
			$permission = $this->routePermission($path, $method);
			foreach ($userIds as $role => $candidateId) {
				$GLOBALS['clm_test_current_user_id'] = $candidateId;
				$result = $permission(new WP_REST_Request($method, '/clm/v1' . $path));
				if (in_array($role, $allowedRoles, true)) {
					self::assertTrue($result, $role . ' should allow ' . $method . ' ' . $path);
				} else {
					self::assertInstanceOf(WP_Error::class, $result, $role . ' should deny ' . $method . ' ' . $path);
					self::assertSame('clm_forbidden', $result->get_error_code(), $role . ' ' . $path);
				}
			}
		}
	}

	/** @return callable(WP_REST_Request):(bool|WP_Error) */
	private function routePermission(string $path, string $method): callable {
		foreach ((array) $GLOBALS['clm_test_registered_rest_routes'] as $route) {
			$args = (array) ($route['args'] ?? array());
			if (
				'clm/v1' === ($route['namespace'] ?? null)
				&& $path === ($route['route'] ?? null)
				&& $method === ($args['methods'] ?? null)
				&& is_callable($args['permission_callback'] ?? null)
			) {
				return $args['permission_callback'];
			}
		}
		self::fail('Route permission callback not registered for ' . $method . ' ' . $path);
	}
}
