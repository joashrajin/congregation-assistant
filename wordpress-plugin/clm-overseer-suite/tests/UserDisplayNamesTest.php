<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\User_Display_Names;
use PHPUnit\Framework\TestCase;

final class UserDisplayNamesTest extends TestCase {
	/** @var array<int,WP_User> */
	private array $savedUsers = array();
	/** @var array<int,array<string,mixed>> */
	private array $savedGetUsersCalls = array();
	private mixed $savedGetUserByCalls = null;
	private string $savedGetUsersError = '';

	protected function setUp(): void {
		parent::setUp();
		$this->savedUsers = is_array($GLOBALS['clm_test_users'] ?? null) ? $GLOBALS['clm_test_users'] : array();
		$this->savedGetUsersCalls = is_array($GLOBALS['clm_test_get_users_calls'] ?? null) ? $GLOBALS['clm_test_get_users_calls'] : array();
		$this->savedGetUserByCalls = $GLOBALS['clm_test_get_user_by_calls'] ?? null;
		$this->savedGetUsersError = (string) ($GLOBALS['clm_test_get_users_error'] ?? '');

		$GLOBALS['clm_test_users'] = array();
		$GLOBALS['clm_test_get_users_calls'] = array();
		$GLOBALS['clm_test_get_user_by_calls'] = array();
		$GLOBALS['clm_test_get_users_error'] = '';
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_users'] = $this->savedUsers;
		$GLOBALS['clm_test_get_users_calls'] = $this->savedGetUsersCalls;
		if (null === $this->savedGetUserByCalls) {
			unset($GLOBALS['clm_test_get_user_by_calls']);
		} else {
			$GLOBALS['clm_test_get_user_by_calls'] = $this->savedGetUserByCalls;
		}
		$GLOBALS['clm_test_get_users_error'] = $this->savedGetUsersError;
		parent::tearDown();
	}

	private function registerUser(int $id, string $displayName): void {
		$user = new WP_User($id);
		$user->display_name = $displayName;
		$GLOBALS['clm_test_users'][$id] = $user;
	}

	public function test_by_ids_skips_get_users_when_no_positive_ids_remain(): void {
		self::assertSame(array(), User_Display_Names::by_ids(array()));
		self::assertSame(array(), User_Display_Names::by_ids(array(0, -1, -42, 0)));
		self::assertSame(array(), $GLOBALS['clm_test_get_users_calls']);
	}

	public function test_by_ids_deduplicates_queries_trims_names_and_omits_blank_or_missing_users(): void {
		$this->registerUser(10, '  Ada Lovelace  ');
		$this->registerUser(20, '   ');
		$this->registerUser(30, '');
		$this->registerUser(40, 'Grace Hopper');

		$names = User_Display_Names::by_ids(array(0, -5, 10, 20, 10, 30, 99, 40, 99));

		self::assertSame(
			array(
				10 => 'Ada Lovelace',
				40 => 'Grace Hopper',
			),
			$names
		);
		self::assertCount(1, $GLOBALS['clm_test_get_users_calls']);
		self::assertSame(
			array(
				'include' => array(10, 20, 30, 99, 40),
				'number'  => 5,
				'fields'  => array('ID', 'display_name'),
			),
			$GLOBALS['clm_test_get_users_calls'][0]
		);
	}

	public function test_revision_actor_name_returns_system_for_missing_null_or_non_positive_actor(): void {
		self::assertSame('System', User_Display_Names::revision_actor_name(array()));
		self::assertSame('System', User_Display_Names::revision_actor_name(array('created_by' => null)));
		self::assertSame('System', User_Display_Names::revision_actor_name(array('created_by' => 0)));
		self::assertSame('System', User_Display_Names::revision_actor_name(array('created_by' => -7)));
		self::assertSame(array(), $GLOBALS['clm_test_get_user_by_calls']);
	}

	public function test_revision_actor_name_preserves_untrimmed_non_blank_display_name(): void {
		$this->registerUser(12, '  Brother Smith  ');

		self::assertSame(
			'  Brother Smith  ',
			User_Display_Names::revision_actor_name(array('created_by' => 12))
		);
		self::assertSame(
			array(array('field' => 'id', 'value' => 12)),
			$GLOBALS['clm_test_get_user_by_calls']
		);
	}

	public function test_revision_actor_name_falls_back_for_blank_or_deleted_users(): void {
		$this->registerUser(15, " \t ");
		$this->registerUser(16, '');

		self::assertSame(
			'Former user #15',
			User_Display_Names::revision_actor_name(array('created_by' => 15))
		);
		self::assertSame(
			'Former user #16',
			User_Display_Names::revision_actor_name(array('created_by' => 16))
		);
		self::assertSame(
			'Former user #404',
			User_Display_Names::revision_actor_name(array('created_by' => 404))
		);
	}
}
