<?php

declare(strict_types=1);

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Security;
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

	public function test_mobile_projections_memoize_participant_away_periods_and_preserve_flags_and_fail_closed_behavior(): void {
		$encrypted = Security::encrypt_json(
			array(
				'awayPeriods' => array(
					array(
						'start' => '2030-07-08',
						'end'   => '2030-07-10',
						'days'  => 'both',
						'note'  => 'Travel',
					),
				),
			),
			'participant.private',
			'participant-memo',
			7
		);

		$make_row = static function (string $id, string $date, string $slot_key, ?string $ciphertext): array {
			return array(
				'id'                        => $id,
				'kind'                      => Service_Schedule::WEEKDAY_GROUP_LEAD,
				'slot_key'                  => $slot_key,
				'assignment_date'           => $date,
				'group_id'                  => 7,
				'group_label'               => 'Group 7',
				'group_active'              => 1,
				'group_deleted_at'          => null,
				'participant_id'            => 'participant-memo',
				'participant_group_id'      => 7,
				'participant_active'        => 1,
				'first_name'                => 'Jordan',
				'last_name'                 => 'Lee',
				'join_date'                 => '2020-01-01',
				'leave_date'                => null,
				'is_elder'                  => 1,
				'is_ministerial_servant'    => 0,
				'away_periods'              => null,
				'private_payload_encrypted' => $ciphertext,
				'row_version'               => 1,
			);
		};

		// Identical needsReview/canEdit results for repeated assignments of the same participant.
		$row_away      = $make_row('asgn-away', '2030-07-09', '2030-W28', $encrypted);
		$row_available = $make_row('asgn-ok', '2030-07-16', '2030-W29', $encrypted);

		$projected = Service_Schedule::mobile_projections(array($row_away, $row_available), false);
		self::assertCount(2, $projected);
		self::assertTrue($projected[0]['needsReview']);
		self::assertFalse($projected[1]['needsReview']);
		self::assertFalse($projected[0]['canEdit']);
		self::assertFalse($projected[1]['canEdit']);
		self::assertSame(Service_Schedule::export_projection($row_away)['needsReview'], $projected[0]['needsReview']);
		self::assertSame(Service_Schedule::export_projection($row_available)['needsReview'], $projected[1]['needsReview']);

		// Proves away_periods are decrypted once per (participant_id, participant_group_id) in one request:
		// the second row reuses the cached decrypted periods from the first row instead of re-decrypting.
		$row_second_with_sentinel = $make_row('asgn-cached', '2030-07-16', '2030-W29', 'not-valid-ciphertext');
		$cached_projected = Service_Schedule::mobile_projections(array($row_away, $row_second_with_sentinel), false);
		self::assertTrue($cached_projected[0]['needsReview']);
		self::assertFalse($cached_projected[1]['needsReview']);

		// Another participant of the same group gets his own away periods, whoever comes first.
		$other_encrypted = Security::encrypt_json(
			array('awayPeriods' => array(array('start' => '2030-07-15', 'end' => '2030-07-17', 'days' => 'both', 'note' => ''))),
			'participant.private',
			'participant-other',
			7
		);
		$row_other_ok   = array_replace($make_row('asgn-other-ok', '2030-07-09', '2030-W28', $other_encrypted), array('participant_id' => 'participant-other'));
		$row_other_away = array_replace($make_row('asgn-other-away', '2030-07-16', '2030-W29', $other_encrypted), array('participant_id' => 'participant-other'));
		self::assertSame(
			array(true, false, false, true),
			array_column(Service_Schedule::mobile_projections(array($row_away, $row_other_ok, $row_available, $row_other_away), false), 'needsReview')
		);

		// Unreadable encrypted payload on the first row keeps fail-closed full-range absence across all rows.
		$row_unreadable_1 = $make_row('asgn-bad-1', '2030-07-09', '2030-W28', 'not-valid-ciphertext');
		$row_unreadable_2 = $make_row('asgn-bad-2', '2030-07-16', '2030-W29', 'not-valid-ciphertext');
		$fail_closed      = Service_Schedule::mobile_projections(array($row_unreadable_1, $row_unreadable_2), false);
		self::assertTrue($fail_closed[0]['needsReview']);
		self::assertTrue($fail_closed[1]['needsReview']);

		// An incomplete row projection still throws even when an earlier row populated the cache.
		$row_incomplete = $row_available;
		unset($row_incomplete['private_payload_encrypted']);
		try {
			Service_Schedule::mobile_projections(array($row_away, $row_incomplete), false);
			self::fail('Expected incomplete participant availability projection to throw.');
		} catch (\RuntimeException $error) {
			self::assertStringContainsString('availability projection is incomplete', $error->getMessage());
		}
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	private function put(array $input): array {
		/** @var array<string,mixed> $result */
		$result = $this->putAuthorized->invoke(null, $input);
		return $result;
	}
}
