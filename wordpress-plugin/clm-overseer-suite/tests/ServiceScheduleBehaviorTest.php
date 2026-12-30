<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Service_Schedule;
use PHPUnit\Framework\TestCase;

final class ServiceScheduleBehaviorWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,mixed>|null */
	public ?array $assignment = null;
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array<string,mixed>> */
	public array $audits = array();
	/** @var list<array{setting_key:string,setting_value:string,is_encrypted:int}> */
	public array $settings = array();
	public bool $groupActive = true;
	public bool $groupDeleted = false;

	public function prepare(string $query, mixed ...$args): string {
		unset($args);
		return $query;
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		return array(7);
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, string $format = ARRAY_A): array {
		unset($format);
		$this->queries[] = $query;
		if (str_contains($query, 'SELECT setting_key,setting_value,is_encrypted')) {
			return $this->settings;
		}
		if (str_contains($query, 'SELECT * FROM %i') && str_contains($query, 'assignment_date >=')) {
			return null === $this->assignment ? array() : array($this->assignment);
		}
		return array();
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if (str_contains($query, 'SELECT active FROM')) {
			if ($this->groupDeleted && str_contains($query, 'deleted_at IS NULL')) {
				return null;
			}
			return $this->groupActive ? '1' : '0';
		}
		if (str_contains($query, 'SELECT id FROM') && str_contains($query, 'active = 1')) {
			return '7';
		}
		return null;
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, string $format = ARRAY_A): ?array {
		unset($format);
		$this->queries[] = $query;
		return $this->assignment;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		return 1;
	}

	/** @param array<string,mixed> $data @param list<string> $formats */
	public function insert(string $table, array $data, array $formats = array()): int|false {
		unset($formats);
		if (str_ends_with($table, 'service_schedule_assignments')) {
			$this->assignment = $data;
			return 1;
		}
		if (str_ends_with($table, 'audit_log')) {
			$this->audits[] = $data;
			++$this->insert_id;
			return 1;
		}
		if (str_ends_with($table, 'service_schedule_revisions') || str_ends_with($table, 'service_schedule_revision_assignments')) {
			return 1;
		}
		return false;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where @param list<string> $formats @param list<string> $whereFormats */
	public function update(string $table, array $data, array $where, array $formats = array(), array $whereFormats = array()): int|false {
		unset($formats, $whereFormats);
		if (! str_ends_with($table, 'service_schedule_assignments') || null === $this->assignment) {
			return false;
		}
		if ((string) ($where['id'] ?? '') !== (string) $this->assignment['id'] || (int) ($where['row_version'] ?? -1) !== (int) $this->assignment['row_version']) {
			return 0;
		}
		$this->assignment = array_merge($this->assignment, $data);
		return 1;
	}

	/** @param array<string,mixed> $where @param list<string> $formats */
	public function delete(string $table, array $where, array $formats = array()): int|false {
		unset($formats);
		if (! str_ends_with($table, 'service_schedule_assignments') || null === $this->assignment) {
			return 0;
		}
		if ((string) ($where['id'] ?? '') !== (string) $this->assignment['id'] || (int) ($where['row_version'] ?? -1) !== (int) $this->assignment['row_version']) {
			return 0;
		}
		$this->assignment = null;
		return 1;
	}
}

final class ServiceScheduleBehaviorTest extends TestCase {
	private mixed $originalWpdb;
	private ServiceScheduleBehaviorWpdb $wpdb;
	private ReflectionMethod $putAuthorized;

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		$this->wpdb = new ServiceScheduleBehaviorWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$GLOBALS['clm_test_congregation_profile'] = array();
		$GLOBALS['clm_test_current_user_id'] = 702;
		$GLOBALS['clm_test_users'][702] = new WP_User(
			702,
			array(Capabilities::ROLE_SERVICE_OVERSEER),
			array(Capabilities::MANAGE_SERVICE_SCHEDULE => true)
		);
		Congregation_Profile::reset();
		Access::refresh_user_groups(702);
		$this->putAuthorized = new ReflectionMethod(Service_Schedule::class, 'put_authorized');
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_current_user_id'] = 0;
		unset($GLOBALS['clm_test_users'][702]);
		$GLOBALS['clm_test_congregation_profile'] = array();
		Congregation_Profile::reset();
	}

	public function test_create_update_stale_write_and_clear_are_optimistically_versioned(): void {
		$created = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-06',
			'groupId' => 7,
			'expectedVersion' => 0,
		));
		self::assertSame(1, $created['assignment']['version']);
		self::assertSame('2030-W27', $created['assignment']['slotKey']);
		self::assertSame(1, $this->wpdb->assignment['row_version']);

		$updated = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-06',
			'groupId' => 7,
			'expectedVersion' => 1,
		));
		self::assertSame(2, $updated['assignment']['version']);
		self::assertSame('2030-07-06', $this->wpdb->assignment['assignment_date']);

		try {
			$this->put(array(
				'kind' => Service_Schedule::CART_GROUP,
				'date' => '2030-07-06',
				'groupId' => 7,
				'expectedVersion' => 1,
			));
			self::fail('Expected the stale service-schedule update to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame('version_conflict', $error->error_code());
		}

		$cleared = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-06',
			'groupId' => 7,
			'expectedVersion' => 2,
			'clear' => true,
		));
		self::assertNull($cleared['assignment']);
		self::assertNull($this->wpdb->assignment);
		self::assertCount(3, $this->wpdb->audits);
		self::assertContains('ROLLBACK', $this->wpdb->queries);
	}

	public function test_cart_assignments_follow_the_configured_weekday_and_legacy_rows_remain_clearable(): void {
		$GLOBALS['clm_test_congregation_profile'] = array('serviceCartDay' => 'wednesday');
		Congregation_Profile::reset();

		try {
			$this->put(array(
				'kind' => Service_Schedule::CART_GROUP,
				'date' => '2030-07-04',
				'groupId' => 7,
				'expectedVersion' => 0,
			));
			self::fail('Expected a cart assignment on the wrong configured weekday to be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame('cart_day_required', $error->error_code());
			self::assertStringContainsString('Wednesday', $error->getMessage());
		}

		$created = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-03',
			'groupId' => 7,
			'expectedVersion' => 0,
		));
		self::assertSame('2030-07-03', $created['assignment']['date']);

		$GLOBALS['clm_test_congregation_profile'] = array('serviceCartDay' => 'thursday');
		Congregation_Profile::reset();
		$cleared = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-03',
			'groupId' => 7,
			'expectedVersion' => 1,
			'clear' => true,
		));
		self::assertNull($cleared['assignment']);
	}

	public function test_disabled_kind_rejects_updates_but_existing_assignment_can_be_cleared(): void {
		$created = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-06',
			'groupId' => 7,
			'expectedVersion' => 0,
		));
		self::assertSame(1, $created['assignment']['version']);

		$definitions = Congregation_Profile::defaults()['serviceScheduleKinds'];
		$definitions[Service_Schedule::CART_GROUP] = array(
			'label' => 'Community cart team',
			'enabled' => false,
		);
		$GLOBALS['clm_test_congregation_profile'] = array('serviceScheduleKinds' => $definitions);
		Congregation_Profile::reset();

		try {
			$this->put(array(
				'kind' => Service_Schedule::CART_GROUP,
				'date' => '2030-07-13',
				'groupId' => 7,
				'expectedVersion' => 0,
			));
			self::fail('Expected a disabled service-schedule kind to reject a new slot.');
		} catch (Domain_Error $error) {
			self::assertSame('kind_disabled', $error->error_code());
		}

		try {
			$this->put(array(
				'kind' => Service_Schedule::CART_GROUP,
				'date' => '2030-07-06',
				'groupId' => 7,
				'expectedVersion' => 1,
			));
			self::fail('Expected a disabled service-schedule kind to reject an update.');
		} catch (Domain_Error $error) {
			self::assertSame('kind_disabled', $error->error_code());
			self::assertStringContainsString('Community cart team', $error->getMessage());
		}
		self::assertSame(1, $this->wpdb->assignment['row_version']);

		$cleared = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-06',
			'groupId' => 7,
			'expectedVersion' => 1,
			'clear' => true,
		));
		self::assertNull($cleared['assignment']);
		self::assertNull($this->wpdb->assignment);
	}

	public function test_existing_assignment_in_a_soft_deleted_group_remains_safely_clearable(): void {
		$created = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-06',
			'groupId' => 7,
			'expectedVersion' => 0,
		));
		self::assertSame(1, $created['assignment']['version']);
		$this->wpdb->groupDeleted = true;

		$cleared = $this->put(array(
			'kind' => Service_Schedule::CART_GROUP,
			'date' => '2030-07-06',
			'groupId' => 7,
			'expectedVersion' => 1,
			'clear' => true,
		));

		self::assertNull($cleared['assignment']);
		self::assertNull($this->wpdb->assignment);
		self::assertTrue(
			(bool) array_filter(
				$this->wpdb->queries,
				static fn(string $query): bool =>
					str_contains($query, 'SELECT active FROM')
					&& ! str_contains($query, 'deleted_at IS NULL')
			)
		);
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	private function put(array $input): array {
		/** @var array<string,mixed> $result */
		$result = $this->putAuthorized->invoke(null, $input);
		return $result;
	}
}
